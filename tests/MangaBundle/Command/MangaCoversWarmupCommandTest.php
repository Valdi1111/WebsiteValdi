<?php

namespace App\Tests\MangaBundle\Command;

use App\MangaBundle\Command\MangaCoversWarmupCommand;
use App\MangaBundle\Repository\PartRepository;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Service\FilterService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * manga:covers:warmup: which images it makes, a cover that cannot be made, and a run that leaves the worker to the others.
 */
class MangaCoversWarmupCommandTest extends TestCase
{
    /** @var list<string> "part filter" */
    private array $made = [];

    /** @var list<string> */
    private array $queued = [];

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
    }

    public function testTheCoversOfEveryPart(): void
    {
        $tester = $this->tester([1 => true, 2 => false, 3 => true]);

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertSame(['1 manga_thumb', '1 manga_cover', '2 manga_thumb', '3 manga_thumb', '3 manga_cover'], $this->made, 'The large one only for the first part of a series');
        $this->assertStringContainsString('3 part(s): 4 image(s) made, 0 error(s).', $tester->getDisplay(), 'The first one was there');
        $this->assertSame([], $this->queued);
    }

    public function testACoverThatCannotBeMadeDoesNotStopTheOthers(): void
    {
        $tester = $this->tester([4 => false, 5 => false]);

        $this->assertSame(Command::SUCCESS, $tester->execute([]), 'Or the queue would run it again');
        $this->assertStringContainsString('No first page', $tester->getDisplay());
        $this->assertSame(['5 manga_thumb'], $this->made);
    }

    public function testALongRunGoesOnInAnotherOne(): void
    {
        $tester = $this->tester(array_fill(10, 100, false), 25);

        $tester->execute([]);

        $this->assertCount(3, $this->made);
        $this->assertSame(['manga:covers:warmup --after=12'], $this->queued);
        $this->assertStringContainsString('97 part(s) left for the next run.', $tester->getDisplay());

        $tester->execute(['--after' => '12']);
        $this->assertSame('13 manga_thumb', $this->made[3]);
    }

    /**
     * @param array<int, bool> $parts   see PartRepository::findWithCover()
     * @param int              $seconds each image takes
     */
    private function tester(array $parts, int $seconds = 0): CommandTester
    {
        $repository = $this->createStub(PartRepository::class);
        $repository->method('findWithCover')->willReturnCallback(static fn (int $after): array => array_filter($parts, static fn (int $id): bool => $id > $after, ARRAY_FILTER_USE_KEY));
        $filterService = $this->createStub(FilterService::class);
        $filterService->method('warmUpCache')->willReturnCallback(function (string $path, string $filter) use ($seconds): bool {
            if ($path === '4') {
                throw new NotLoadableException('No first page');
            }
            $this->clock->sleep($seconds);
            $this->made[] = "$path $filter";

            return $this->made !== ['1 manga_thumb'];
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (RunCommandMessage $message): Envelope {
            $this->queued[] = $message->input;

            return new Envelope($message);
        });

        return new CommandTester(new MangaCoversWarmupCommand($repository, $filterService, $this->createStub(EntityManagerInterface::class), $bus, $this->clock));
    }
}
