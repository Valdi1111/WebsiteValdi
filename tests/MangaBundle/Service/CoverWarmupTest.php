<?php

namespace App\Tests\MangaBundle\Service;

use App\MangaBundle\Command\MangaCoversWarmupCommand;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Service\CoverProgress;
use App\MangaBundle\Service\CoverWarmup;
use App\Tests\MangaBundle\MangaFixture;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Service\FilterService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Which covers are made, how far they are, one that cannot be made, and a run that leaves the worker to the others.
 */
class CoverWarmupTest extends TestCase
{
    /** @var array<int, bool> see PartRepository::findWithCover() */
    private array $parts = [];

    /** @var list<string> "part filter" of the images that are there */
    private array $stored = [];

    /** @var list<string> */
    private array $queued = [];

    /** How long an image takes */
    private int $seconds = 0;

    private MockClock $clock;
    private CoverProgress $progress;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
        $this->progress = new CoverProgress(new ArrayAdapter());
    }

    public function testOnlyTheMissingOnes(): void
    {
        $this->parts = [1 => true, 2 => false, 3 => true];
        $this->stored = ['1 manga_thumb', '2 manga_thumb'];

        $this->warmup()->start();
        $this->assertSame(['queued', 2, 0], $this->state(), 'The second one is there');
        $this->assertSame(['manga:covers:warmup'], $this->queued);

        $this->warmup()->run();
        $this->assertSame(['completed', 2, 2], $this->state());
        $this->assertSame(['1 manga_thumb', '2 manga_thumb', '1 manga_cover', '3 manga_thumb', '3 manga_cover'], $this->stored, 'The large one only for the first part of a series');
        $this->assertCount(1, $this->queued);
    }

    public function testNothingIsMissing(): void
    {
        $this->parts = [2 => false];
        $this->stored = ['2 manga_thumb'];

        $this->warmup()->start();

        $this->assertSame([null, []], [$this->progress->get(), $this->queued], 'Most of the scans: no banner');
    }

    public function testALongRunGoesOnInAnotherOne(): void
    {
        $this->parts = array_fill(10, 5, false);
        $this->seconds = 25;
        $this->warmup()->start();

        $run = $this->warmup()->run();
        $this->assertSame(['queued', 5, 3], $this->state());
        $this->assertCount(2, $this->queued);

        // Meanwhile a scan finds another part, and a page makes one of the covers
        $this->parts[20] = false;
        $this->stored[] = '14 manga_thumb';
        $this->warmup()->start();
        $this->assertCount(2, $this->queued, 'The one that waits makes it too');

        $this->assertSame($run['id'], $this->warmup()->run()['id'], 'The page goes on with the same one');
        $this->assertSame(['completed', 5, 5], $this->state());
        $this->assertContains('20 manga_thumb', $this->stored);
    }

    public function testACoverThatCannotBeMadeIsTriedOnce(): void
    {
        $this->parts = [4 => false, 5 => false, 6 => false, 7 => false];
        $this->seconds = 40;

        $command = new CommandTester(new MangaCoversWarmupCommand($this->warmup()));
        $command->execute([]);
        $this->assertSame(['queued', 4, 3], $this->state());
        $this->assertStringContainsString('1 cover(s) left for the next run', $command->getDisplay());

        $command->execute([]);
        $this->assertSame(['completed', 4, 4], $this->state());
        $this->assertSame([['id' => 4, 'series' => 'A', 'part' => 'Chapter 4.zip', 'error' => 'No first page']], $this->progress->get()['errors'] ?? null);
        $this->assertStringContainsString('Chapter 4.zip', $command->getDisplay());
        $this->assertStringContainsString('4 of 4 missing cover(s) done, 1 error(s).', $command->getDisplay());
    }

    /**
     * @return array{string, int, int} status, total, processed
     */
    private function state(): array
    {
        $run = $this->progress->get();

        return [$run['status'], $run['total'], $run['processed']];
    }

    private function warmup(): CoverWarmup
    {
        $repository = $this->createStub(PartRepository::class);
        $repository->method('findWithCover')->willReturnCallback(fn (): array => $this->parts);
        $repository->method('find')->willReturnCallback(static fn (int $id): Part => new Part(new Series(MangaFixture::library(), 'A'), "Chapter $id.zip", PartType::Archive));
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('isStored')->willReturnCallback(fn (string $path, string $filter): bool => in_array("$path $filter", $this->stored, true));
        $filterService = $this->createStub(FilterService::class);
        $filterService->method('warmUpCache')->willReturnCallback(function (string $path, string $filter): bool {
            if ($path === '4') {
                throw new NotLoadableException('No first page');
            }
            $this->clock->sleep($this->seconds);
            $this->stored[] = "$path $filter";

            return true;
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (RunCommandMessage $message, array $stamps): Envelope {
            $this->assertSame(['core_async'], $stamps[0]->getTransportNames());
            $this->queued[] = $message->input;

            return new Envelope($message);
        });

        return new CoverWarmup($repository, $cacheManager, $filterService, $this->progress, $bus, $this->clock);
    }
}
