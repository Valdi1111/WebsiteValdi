<?php

namespace App\Tests\MangaBundle\Service;

use App\CoreBundle\Service\Metadata\MetadataMatcher;
use App\MangaBundle\Command\MetadataRefreshCommand;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Model\LibraryContent;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Repository\LibraryRepository;
use App\MangaBundle\Service\CoverWarmup;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\MetadataRefresher;
use App\MangaBundle\Service\MetadataRefreshProgress;
use App\MangaBundle\Service\MetadataRefreshStarter;
use App\MangaBundle\Service\PartCache;
use App\MangaBundle\Service\PartFinder;
use App\MangaBundle\Service\PartMetadataRefresher;
use App\Tests\MangaBundle\MangaFixture;
use App\Tests\MangaBundle\MetadataTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A refresh from the button to its end: what is queued, what each series gets, and when it stops.
 */
class MetadataRefresherTest extends TestCase
{
    use MetadataTestTrait {
        setUp as private setUpTables;
    }

    private MetadataRefreshProgress $progress;
    private Library $library;

    /** @var list<string> */
    private array $queued = [];

    protected function setUp(): void
    {
        $this->setUpTables();
        $this->library = MangaFixture::library(1, $this->fixture->root);
        $this->progress = new MetadataRefreshProgress(new ArrayAdapter(), new LockFactory(new InMemoryStore()));
        $this->answers = [
            '/v1/series/search' => new JsonMockResponse(['data' => []]),
            '/v1/series/search?q=Solo' => self::fixture('search.json'),
            '/v1/series/3397' => new JsonMockResponse(['data' => ['id' => 3397, 'state' => 'active', 'title' => 'Solo Leveling', 'type' => 'manhwa', 'year' => 2018]]),
            '/v1/series/3397/works' => self::fixture('works-3397.json'),
        ];
    }

    public function testTheWholeLibrary(): void
    {
        $matched = $this->addSeries(5, 'Mine', 3397);
        $this->addSeries(6, 'Solo Leveling');
        $this->addSeries(7, 'Unknown');
        $byHand = $this->addSeries(8, 'Solo Leveling 2');
        $this->seriesMetadataRepository()->findOrNew($byHand)->setMatch(true, $this->clock->now());

        $this->starter()->start($this->library, null, null, false);

        $this->assertSame(['manga:metadata:refresh 1'], $this->queued);
        $summary = $this->progress->of($this->library)->summary();
        $this->assertSame(['queued', 4, 0], [$summary['status'], $summary['total'], $summary['processed']]);
        $this->assertArrayNotHasKey('work', $summary);

        $run = $this->refresher()->run($this->library);

        $this->assertSame(['completed', 4, 4, []], [$run['status'], $run['total'], $run['processed'], $run['errors']]);
        $this->assertSame([['id' => 7, 'title' => 'Unknown'], ['id' => 8, 'title' => 'Solo Leveling 2']], $run['unmatched']);
        $this->assertSame([3397, 3397, null, null], array_values(array_map(static fn ($series): ?int => $series->getMangabakaId(), $this->series)));
        $this->assertSame(2018, $this->seriesMetadata[$matched->getId()]->getYear());
        $this->assertSame([false, true], [$this->seriesMetadata[6]->isMatchManual(), $this->seriesMetadata[8]->isMatchManual()]);
        $this->assertNotNull($this->seriesMetadata[7]->getMatchTried(), 'The next scan does not look for it again');
        $this->assertSame(2, count(array_filter($this->asked, static fn (string $path): bool => str_contains($path, 'search'))), 'Not for the one whose match an admin removed');
        $this->assertCount(1, $this->queued);
    }

    public function testTheTypeAndTheNamesOfANewSeries(): void
    {
        $this->addSeries(5, 'Solo Leveling')->setTitle('Only I');
        $this->addSeries(6, 'Solo Leveling (2018)')->getLibrary()->setContent(LibraryContent::Manga);

        $this->starter()->start($this->library, null, null, false);
        $run = $this->refresher()->run($this->library);

        $this->assertSame(3397, $this->series[5]->getMangabakaId(), 'The title an admin chose, then the folder');
        $this->assertSame([['id' => 6, 'title' => 'Solo Leveling (2018)']], $run['unmatched'], 'It is a manhwa');
    }

    public function testSomeSeriesAndSomeParts(): void
    {
        $series = $this->addSeries(5, 'A', 3397);
        $this->addSeries(6, 'B', 3397);
        $this->fixture->archive('B/v01.cbz', ['1.jpg']);
        foreach ([11 => 'v01.cbz', 12 => 'v02.cbz'] as $id => $path) {
            $this->addPart($id, $this->series[6], $path, PartKind::Volume);
        }

        $this->starter()->start($this->library, [5], [11, 12], false);
        $run = $this->refresher()->run($this->library);

        $this->assertSame([3, 3], [$run['total'], $run['processed']], 'A series and two parts');
        $this->assertSame([['series' => 'B', 'part' => 'v02.cbz', 'error' => 'It is not in the folder of the series any more, or it is ignored.']], $run['errors']);
        $this->assertSame([1.0, '2021-03-02'], [$this->parts[11]->getNumber(), $this->partMetadata[11]->getReleaseDate()]);
        $this->assertArrayNotHasKey(6, $this->seriesMetadata, 'Only its parts');
        $this->assertSame('Solo Leveling', $series->getTitle());
        $this->assertSame(['manga:metadata:refresh 1', 'covers'], $this->queued, 'The first pages are made again');
    }

    public function testWhatIsAddedToARunThatGoesOn(): void
    {
        $this->addSeries(5, 'A', 3397);
        $this->addSeries(6, 'B', 3397);

        $this->starter()->start($this->library, [5], null, false);
        $this->starter()->start($this->library, [5, 6], null, false);

        $this->assertCount(1, $this->queued);
        $this->assertSame(2, $this->progress->of($this->library)->get()['total'], 'Series 5 is there already');

        $this->starter()->start($this->library, [5], null, true);
        $this->assertSame(3, $this->progress->of($this->library)->get()['total'], 'This one also replaces the locked fields');
        $this->assertSame(3, $this->refresher()->run($this->library)['processed']);
    }

    public function testNothingOfThisLibrary(): void
    {
        $this->starter()->start($this->library, [], [99], false);

        $summary = $this->progress->of($this->library)->summary();
        $this->assertSame(['completed', 0], [$summary['status'], $summary['total']]);
        $this->assertSame([], $this->queued);
    }

    public function testTheNewSeriesAfterAScan(): void
    {
        $this->addSeries(5, 'Solo Leveling');
        $this->addSeries(6, 'Matched', 3397);
        $this->addSeries(7, 'Tried');
        $this->seriesMetadataRepository()->findOrNew($this->series[7])->setMatch(false, $this->clock->now());

        $this->starter()->startNew($this->library);
        $this->refresher()->run($this->library);

        $this->assertSame(3397, $this->series[5]->getMangabakaId());
        $this->assertArrayNotHasKey(6, $this->seriesMetadata);

        $this->starter()->startNew($this->library);
        $this->assertCount(1, $this->queued, 'Nothing new');
    }

    public function testTheSeriesNotFoundAreLookedForAgain(): void
    {
        $this->addSeries(5, 'Solo Leveling');
        $this->addSeries(6, 'Its match was removed');
        $this->seriesMetadataRepository()->findOrNew($this->series[5])->setMatch(false, $this->clock->now());
        $this->seriesMetadataRepository()->findOrNew($this->series[6])->setMatch(true, $this->clock->now());

        $this->starter()->startAgain($this->library);
        $run = $this->refresher()->run($this->library);

        $this->assertSame([3397, null], [$this->series[5]->getMangabakaId(), $this->series[6]->getMangabakaId()]);
        $this->assertSame(1, $run['total'] ?? null);
    }

    public function testASeriesThatIsMatchedOrDeletedDuringItsSearch(): void
    {
        $matched = $this->addSeries(5, 'A');
        $this->addSeries(6, 'B');
        $this->meanwhile['/v1/series/search?q=A'] = static fn () => $matched->setMangabakaId(1995);
        $this->meanwhile['/v1/series/search?q=B'] = function (): void {
            unset($this->series[6]);
        };

        $this->starter()->startNew($this->library);
        $run = $this->refresher()->run($this->library);

        $this->assertSame(['completed', [], []], [$run['status'], $run['unmatched'], $run['errors']]);
        $this->assertSame([1995, []], [$matched->getMangabakaId(), $this->seriesMetadata]);
    }

    public function testALongRunGoesOnInAnotherOne(): void
    {
        foreach (range(1, 60) as $id) {
            $this->addSeries($id, "Series $id");
        }
        $this->starter()->start($this->library, null, null, false);

        $run = $this->refresher()->run($this->library);

        $this->assertSame(['queued', 60, 31], [$run['status'], $run['total'], $run['processed']], 'Two seconds between the searches');
        $this->assertSame(['manga:metadata:refresh 1', 'manga:metadata:refresh 1'], $this->queued);
        $this->assertSame(['completed', 60], array_values(array_intersect_key($this->refresher()->run($this->library), ['status' => 0, 'processed' => 0])));
        $this->assertCount(60, $this->progress->of($this->library)->get()['unmatched']);
    }

    public function testAnErrorOnOneSeriesDoesNotStopTheOthers(): void
    {
        $this->addSeries(5, 'Broken', 7);
        $this->addSeries(6, 'Gone', 8);
        $this->addSeries(9, 'Mine', 3397);
        $this->answers['/v1/series/7'] = new MockResponse('', ['http_code' => 500]);
        $this->answers['/v1/series/8'] = new MockResponse('', ['http_code' => 404]);

        $this->starter()->start($this->library, null, null, false);
        $run = $this->refresher()->run($this->library);

        $this->assertSame(['completed', 3], [$run['status'], $run['processed']]);
        $this->assertSame([
            ['series' => 'Broken', 'part' => null, 'error' => 'MangaBaka answered with an error.'],
            ['series' => 'Gone', 'part' => null, 'error' => 'MangaBaka does not have this series.'],
        ], $run['errors']);
        $this->assertSame(2018, $this->seriesMetadata[9]->getYear());
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function stops(): iterable
    {
        yield 'unreachable' => [new MockResponse('', ['error' => 'Host unreachable'])];
        yield 'too many requests, also after the retries of the client' => [new MockResponse('', ['http_code' => 429])];
    }

    #[DataProvider('stops')]
    public function testItIsNotAskedAgain(MockResponse $answer): void
    {
        $this->addSeries(5, 'A');
        $this->addSeries(6, 'B');
        $this->answers = ['/' => $answer];
        $this->starter()->startNew($this->library);

        $run = $this->refresher()->run($this->library);

        $this->assertCount(1, $this->asked);
        $this->assertSame(['failed', 0, 'MangaBaka cannot be reached: try again later.', []], [$run['status'], $run['processed'], $run['error'], $run['work']]);
        $this->starter()->startNew($this->library);
        $this->assertSame(2, $this->progress->of($this->library)->get()['total'], 'The next scan looks for both');
    }

    public function testTheCoversOfPartsAreMadeAlsoWhenMangaBakaCannotBeReached(): void
    {
        $this->fixture->archive('B/v01.cbz', ['1.jpg']);
        $this->addPart(11, $this->addSeries(6, 'B', 3397), 'v01.cbz', PartKind::Volume);
        $this->answers = ['/' => new MockResponse('', ['error' => 'Host unreachable'])];
        $this->starter()->start($this->library, [], [11], false);

        $run = $this->refresher()->run($this->library);

        $this->assertSame('failed', $run['status']);
        $this->assertContains('11', $this->forgotten, 'Its file was read again before MangaBaka was asked');
        $this->assertSame(['manga:metadata:refresh 1', 'covers'], $this->queued);
    }

    public function testTheCommand(): void
    {
        $this->addSeries(5, 'Broken', 7);
        $this->answers['/v1/series/7'] = new MockResponse('', ['http_code' => 500]);
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['library' => '1']));
        $this->assertStringContainsString('Nothing is queued', $tester->getDisplay());

        $this->starter()->start($this->library, null, null, false);
        $this->assertSame(Command::SUCCESS, $tester->execute(['library' => '1']), 'Or the queue would run it again');
        $this->assertStringContainsString('1 of 1 done, 0 not matched, 1 error(s).', $tester->getDisplay());

        $this->starter()->start($this->library, null, null, false);
        $this->answers = ['/' => new MockResponse('', ['error' => 'Host unreachable'])];
        $this->assertSame(Command::FAILURE, $tester->execute(['library' => '1']));
        $this->assertSame(Command::FAILURE, $tester->execute(['library' => '2']));
        $this->assertStringContainsString('Library 2 not found.', $tester->getDisplay());
    }

    private function tester(): CommandTester
    {
        $libraries = $this->createStub(LibraryRepository::class);
        $libraries->method('find')->willReturnCallback(fn (int $id): ?Library => $id === 1 ? $this->library : null);

        return new CommandTester(new MetadataRefreshCommand($libraries, $this->refresher()));
    }

    private function starter(): MetadataRefreshStarter
    {
        $repository = $this->seriesMetadataRepository();
        $repository->method('findSeriesIds')->willReturnCallback(fn (Library $library, ?array $ids): array => array_values(array_filter(array_keys($this->series), static fn (int $id): bool => $ids === null || in_array($id, $ids, true))));
        $repository->method('findUntriedSeriesIds')->willReturnCallback(fn (): array => array_values(array_filter(
            array_keys($this->series),
            fn (int $id): bool => $this->series[$id]->getMangabakaId() === null && ($this->seriesMetadata[$id] ?? null)?->getMatchTried() === null,
        )));
        $repository->method('forgetTries')->willReturnCallback(function (): void {
            foreach ($this->seriesMetadata as $id => $metadata) {
                if ($this->series[$id]->getMangabakaId() === null && !$metadata->isMatchManual()) {
                    unset($this->seriesMetadata[$id]);
                }
            }
        });

        return new MetadataRefreshStarter($this->progress, $repository, $this->partRepository(), $this->bus());
    }

    private function refresher(): MetadataRefresher
    {
        $parts = new PartMetadataRefresher(new MangaFolder(), new PartFinder(), $this->partRepository(), $this->seriesMetadataRepository(), new PartCache($this->cacheManager(), new ArrayAdapter(), $this->coverStore()), $this->updater(), $this->metadataEntityManager());
        $covers = $this->createStub(CoverWarmup::class);
        $covers->method('start')->willReturnCallback(function (): void {
            $this->queued[] = 'covers';
        });

        return new MetadataRefresher($this->progress, $this->seriesRepository(), $this->partRepository(), $this->seriesMetadataRepository(), new MetadataMatcher($this->client()), $this->updater(), $parts, $covers, $this->metadataEntityManager(), $this->bus(), $this->clock);
    }

    private function bus(): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (RunCommandMessage $message): Envelope {
            $this->queued[] = $message->input;

            return new Envelope($message);
        });

        return $bus;
    }
}
