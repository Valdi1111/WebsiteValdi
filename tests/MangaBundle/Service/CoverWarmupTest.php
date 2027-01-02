<?php

namespace App\Tests\MangaBundle\Service;

use App\MangaBundle\Command\MangaCoversWarmupCommand;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Service\CoverProgress;
use App\MangaBundle\Service\CoverWarmup;
use App\MangaBundle\Service\Live\LivePublisher;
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
    /** @var array<int, bool> whether each one is the first of its series. The series of 12 is 1, the one of 4 is 0 */
    private array $parts = [];

    /** @var list<list<int>> the series of each update for the pages */
    private array $told = [];

    /** @var list<string> "part filter" of the images that are there */
    private array $stored = [];

    /** @var list<string> */
    private array $queued = [];

    /** What happens while the first image is made */
    private ?\Closure $meanwhile = null;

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

        $this->assertSame([null, []], [$this->progress->get(), $this->queued], 'Most of the scans: nothing in the panel');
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

    public function testWhatIsMissingSinceTheRunBegan(): void
    {
        $this->parts = [4 => false, 11 => false];
        $this->meanwhile = function (): void {
            // An admin restores a chapter: its request asks for the covers too
            $this->parts[12] = false;
            $this->warmup()->start();
        };

        $this->warmup()->run();
        $this->assertSame(['queued', 2, 2], $this->state());
        $this->assertCount(1, $this->queued, 'Not for the one that cannot be made');

        $this->warmup()->run();
        $this->assertSame(['completed', 3, 3], $this->state());
        $this->assertContains('12 manga_thumb', $this->stored);
        $this->assertCount(1, $this->queued);
    }

    public function testThePagesAreTold(): void
    {
        $this->parts = [11 => true, 21 => true, 12 => false, 4 => false, 22 => false, 31 => true];
        $this->seconds = 1;

        // The first of a series has two images; 4 cannot be made
        $this->warmup()->run();

        $this->assertSame([[1, 2], [1, 2, 3]], $this->told, 'Every few seconds, then at the end');
    }

    public function testThePagesAreToldBeforeTheNextRun(): void
    {
        $this->parts = [11 => false, 12 => false, 21 => false];
        $this->seconds = 30;

        $this->warmup()->run();
        $this->assertSame([[1], [1]], $this->told);
        $this->assertSame('queued', $this->state()[0]);

        $this->warmup()->run();
        $this->assertSame([[1], [1], [2]], $this->told);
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

    public function testAPartThatIsDeletedMeanwhileIsNotAnError(): void
    {
        $this->parts = [11 => false, 12 => false, 21 => false];
        $this->meanwhile = function (): void {
            unset($this->parts[12]);
        };

        $this->warmup()->run();

        $this->assertSame(['completed', 2, 2], $this->state());
        $this->assertSame([], $this->progress->get()['errors'] ?? null);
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
        $repository->method('findWithCover')->willReturnCallback(fn (): array => array_combine($ids = array_keys($this->parts), array_map(static fn (int $id, bool $first): array => ['series' => intdiv($id, 10), 'first' => $first], $ids, $this->parts)));
        $repository->method('find')->willReturnCallback(fn (int $id): ?Part => !isset($this->parts[$id]) ? null : new Part(new Series(MangaFixture::library(), 'A'), "Chapter $id.zip", PartType::Archive));
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('isStored')->willReturnCallback(fn (string $path, string $filter): bool => in_array("$path $filter", $this->stored, true));
        $filterService = $this->createStub(FilterService::class);
        $filterService->method('warmUpCache')->willReturnCallback(function (string $path, string $filter): bool {
            if ($path === '4' || !isset($this->parts[(int) $path])) {
                throw new NotLoadableException('No first page');
            }
            $this->clock->sleep($this->seconds);
            $this->stored[] = "$path $filter";
            [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
            $meanwhile === null || $meanwhile();

            return true;
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (RunCommandMessage $message, array $stamps): Envelope {
            $this->assertSame(['operations_async'], $stamps[0]->getTransportNames());
            $this->queued[] = $message->input;

            return new Envelope($message);
        });

        $live = $this->createStub(LivePublisher::class);
        $live->method('covers')->willReturnCallback(function (array $series): void {
            $this->told[] = $series;
        });

        return new CoverWarmup($repository, $cacheManager, $filterService, $this->progress, $live, $bus, $this->clock);
    }
}
