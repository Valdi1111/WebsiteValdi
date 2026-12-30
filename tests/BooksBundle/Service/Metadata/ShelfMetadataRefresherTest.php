<?php

namespace App\Tests\BooksBundle\Service\Metadata;

use App\BooksBundle\Command\BooksShelvesRefreshCommand;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Repository\LibraryRepository;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\BookWorkRunner;
use App\BooksBundle\Service\CoverWarmup;
use App\BooksBundle\Service\Metadata\ShelfMetadataProgress;
use App\BooksBundle\Service\Metadata\ShelfMetadataRefresher;
use App\Tests\BooksBundle\ShelfMetadataTestTrait;
use Doctrine\ORM\EntityManagerInterface;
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
 * A refresh of the metadata of the shelves from the button to its end: what is queued, what each shelf gets, what the pages
 * are told, and when it stops.
 */
class ShelfMetadataRefresherTest extends TestCase
{
    use ShelfMetadataTestTrait {
        setUp as private setUpTables;
    }

    private const string COMMAND = 'books:shelves:refresh 3';

    private ShelfMetadataProgress $progress;

    /** @var list<string> the commands sent to the worker */
    private array $queued = [];

    /** How many times the open pages were told */
    private int $told = 0;

    /** Whether a database that refuses a row has closed the entity manager */
    private bool $isClosed = false;

    protected function setUp(): void
    {
        $this->setUpTables();
        $this->progress = new ShelfMetadataProgress(new ArrayAdapter(), new LockFactory(new InMemoryStore()));
    }

    public function testTheWholeLibrary(): void
    {
        $this->addShelf(5, 'Matched', 85198, 677);
        $this->addShelf(6, 'Spice and Wolf');
        $this->addShelf(7, 'Unknown');
        $this->metadataRepository()->findOrNew($this->addShelf(8, 'Spice and Wolf 2'))->setMatch(true, $this->clock->now());

        $this->refresher()->start($this->library);

        $this->assertSame([self::COMMAND], $this->queued);
        $this->assertSame(['queued', 4, 0], $this->state());

        $run = $this->refresher()->run($this->library);

        $this->assertSame(['completed', 4, 4], $this->state());
        $this->assertSame([[], [['id' => 7, 'name' => 'Unknown'], ['id' => 8, 'name' => 'Spice and Wolf 2']]], [$run['errors'], $run['unmatched']]);
        $this->assertSame([85198, 84752, null, null], array_values(array_map(static fn ($shelf): ?int => $shelf->getMangabakaId(), $this->shelves)));
        $this->assertSame(['Matched', 'Spice and Wolf'], [$this->shelves[5]->getName(), $this->shelves[6]->getName()], 'The link of the first one to RanobeDB is not certain');
        $this->assertSame([2016, 2006], [$this->metadata[5]->getYear(), $this->metadata[6]->getYear()]);
        $this->assertSame([[677], [677, 6039]], array_map(fn (int $id): array => array_column(self::seriesOf($this->shelves[$id]), 0), [5, 6]), 'So it has no related ones');
        $this->assertNotNull($this->metadata[7]->getMatchTried(), 'The next night does not look for it again');
        $this->assertCount(1, array_filter($this->asked, static fn (string $path): bool => str_contains($path, 'search')), 'Not for the one whose match an admin removed');
        $this->assertSame([[self::COMMAND], true], [$this->queued, $this->told > 0]);
    }

    public function testAShelfThatOnlyRanobeDbKnows(): void
    {
        $this->addShelf(5, 'Spice and Wolf Series');
        $this->answers = ['/v1/' => new JsonMockResponse(['data' => ['series' => []]]), '/v1/series/search' => new JsonMockResponse(['data' => []])];

        $this->refresher()->start($this->library, 5);
        $run = $this->refresher()->run($this->library);

        $this->assertSame('Spice and Wolf', $this->shelves[5]->getName());
        $this->assertSame([['id' => 5, 'name' => 'Spice and Wolf Series']], $run['unmatched']);
    }

    public function testASeriesWithoutATitleInLatinLettersGivesTheMatchButNotTheName(): void
    {
        $shelf = $this->addShelf(5, 'Folder', ranobedbId: 9)->setRanobedbManual(true);
        $this->ranobeDb['/series/9'] = new JsonMockResponse(['series' => ['id' => 9, 'lang' => 'ja', 'title' => '狼と香辛料', 'anilist_id' => 39115, 'books' => []]]);

        $this->refresher()->startAgain($shelf);
        $this->refresher()->run($this->library);

        $this->assertSame([84752, 'Folder'], [$shelf->getMangabakaId(), $shelf->getName()]);
    }

    public function testTheSeriesThatAnAdminChoseIsTrustedInEveryRun(): void
    {
        $shelf = $this->addShelf(5, 'My folder', ranobedbId: 677)->setRanobedbManual(true);
        $answers = $this->answers;
        $this->answers = ['/' => new MockResponse('', ['error' => 'Host unreachable'])];
        $this->refresher()->startAgain($shelf);
        $this->assertSame('failed', $this->refresher()->run($this->library)['status']);
        $this->answers = $answers;

        $this->refresher()->startNew($this->library);
        $this->refresher()->run($this->library);

        $this->assertSame([84752, 'Spice and Wolf'], [$shelf->getMangabakaId(), $shelf->getName()], 'Also in the next night');

        $this->metadata[5]->lock('title');
        $shelf->setName('My name');
        $this->refresher()->start($this->library, 5, true);
        $this->refresher()->run($this->library);
        $this->assertSame('Spice and Wolf', $shelf->getName(), 'With the locked fields too');

        $other = $this->addShelf(6, 'Another folder', ranobedbId: 677);
        $this->refresher()->startAgain($other);
        $this->refresher()->run($this->library);

        $this->assertSame([null, 'Another folder'], [$other->getMangabakaId(), $other->getName()]);
    }

    public function testTheTitleOfRanobeDbForAShelfWhoseMatchWasRemoved(): void
    {
        $shelf = $this->addShelf(5, 'Spice and Wolf Series');
        $this->metadataRepository()->findOrNew($shelf)->setMatch(true, $this->clock->now());

        $this->refresher()->start($this->library, 5);
        $run = $this->refresher()->run($this->library);

        $this->assertSame(['Spice and Wolf', null, true], [$shelf->getName(), $shelf->getMangabakaId(), $this->metadata[5]->isMatchManual()]);
        $this->assertSame([[], [['id' => 5, 'name' => 'Spice and Wolf Series']]], [$this->asked, $run['unmatched']], 'It is not looked for on MangaBaka');
    }

    public function testTheTitleOfTheSeriesThatAnAdminWroteForAMatchOfTheirs(): void
    {
        $shelf = $this->addShelf(5, 'Folder', 84752, 677)->setName('Folder: A Side Story')->setRanobedbManual(true);
        $this->metadataRepository()->findOrNew($shelf)->setProviderTitle('Folder: A Side Story')->setMatch(true, $this->clock->now());

        $this->refresher()->startAgain($shelf);
        $this->refresher()->run($this->library);

        $this->assertSame([84752, 'Spice and Wolf', true], [$shelf->getMangabakaId(), $shelf->getName(), $this->metadata[5]->isMatchManual()]);
    }

    public function testANumberThatWasEmptiedIsNotTrusted(): void
    {
        $shelf = $this->addShelf(5, 'Wolf', ranobedbId: 9)->setRanobedbManual(true);
        $this->refresher()->startAgain($shelf);
        // Found by the name, which its title only holds
        $shelf->setRanobedbId(677)->setRanobedbManual(false);
        $this->refresher()->startAgain($shelf);

        $this->refresher()->run($this->library);

        $this->assertSame([null, 'Wolf'], [$shelf->getMangabakaId(), $shelf->getName()]);
        $this->assertSame(['completed', 2, 2], $this->state());
    }

    public function testAnotherNumberWhileTheFirstOneIsRead(): void
    {
        $shelf = $this->addShelf(5, 'Folder', ranobedbId: 9)->setRanobedbManual(true);
        $this->ranobeDb['/series/9'] = new JsonMockResponse(['series' => ['id' => 9, 'lang' => 'en', 'title' => 'Another saga', 'anilist_id' => null, 'books' => []]]);
        $this->meanwhile['/series/9'] = function () use ($shelf): void {
            $this->updater()->forgetSeries($shelf);
            $shelf->setRanobedbId(677);
            $this->refresher()->startAgain($shelf);
        };

        $this->refresher()->startAgain($shelf);
        $run = $this->refresher()->run($this->library);

        $this->assertSame([677, 84752, 'Spice and Wolf'], [$shelf->getRanobedbId(), $shelf->getMangabakaId(), $shelf->getName()]);
        $this->assertSame([['completed', 2, 2], [], []], [$this->state(), $run['errors'], $run['unmatched']]);
        $this->assertSame(['/v1/source/anilist/39115', '/v1/series/84752'], $this->asked, 'Nothing is looked for with the first one');
    }

    public function testWithTheLockedFieldsToo(): void
    {
        $shelf = $this->addShelf(5, 'Spice and Wolf', 84752, 677)->setName('My name');
        $this->metadataRepository()->findOrNew($shelf)->edit('Mine', [], [], [], null, null)->lock('title');

        $this->refresher()->start($this->library, 5);
        $this->refresher()->start($this->library, 5, true);
        $this->assertSame(['queued', 2, 0], $this->state(), 'It is not the same');
        $this->refresher()->run($this->library);

        $this->assertSame(['Spice and Wolf', []], [$shelf->getName(), $this->metadata[5]->getLockedFields()]);
        $this->assertCount(1, $this->queued);
    }

    public function testAShelfThatWasNeverLookedForIsQueuedOnce(): void
    {
        $this->addShelf(5, 'Unknown');
        $this->addShelf(6, 'Matched', 84752);
        $this->addShelf(7, 'Gone')->setMissing(true);

        $this->refresher()->startNew($this->library);
        $this->assertSame(['queued', 1, 0], $this->state());
        $this->refresher()->startNew($this->library);
        $this->assertSame(['queued', 1, 0], $this->state(), 'It waits');

        $this->refresher()->run($this->library);
        $this->refresher()->startNew($this->library);

        $this->assertSame([self::COMMAND], $this->queued, 'It was looked for');
    }

    public function testNothingToRefresh(): void
    {
        $this->addShelf(7, 'Gone')->setMissing(true);

        $this->refresher()->start($this->library);
        $this->refresher()->start($this->library, 7);

        $this->assertSame([], $this->queued);
        $this->assertNull($this->progress->of($this->library)->get(), 'Nor a row in the panel');
        $this->assertNull($this->refresher()->run($this->library));
    }

    public function testAShelfDeletedSinceItWasQueued(): void
    {
        $this->addShelf(5, 'Unknown');
        $this->refresher()->start($this->library);
        unset($this->shelves[5]);

        $run = $this->refresher()->run($this->library);

        $this->assertSame(['completed', [], []], [$run['status'], $run['errors'], $run['unmatched']]);
    }

    public function testALongRunGoesOnInAnotherOne(): void
    {
        foreach (range(1, 40) as $id) {
            $this->addShelf($id, "Shelf $id");
        }
        $this->refresher()->start($this->library);

        $this->refresher()->run($this->library);

        [$status, $total, $processed] = $this->state();
        $this->assertSame(['queued', 40], [$status, $total]);
        $this->assertGreaterThan(20, $processed);
        $this->assertLessThan(40, $processed, 'Two seconds between the searches');
        $this->assertSame(1, $this->told, 'The pages load again once');
        $this->assertSame([self::COMMAND, self::COMMAND], $this->queued);

        $this->refresher()->run($this->library);
        $this->assertSame(['completed', 40, 40], $this->state());
        $this->assertCount(40, $this->progress->of($this->library)->get()['unmatched']);
    }

    public function testAnErrorOnOneShelfDoesNotStopTheOthers(): void
    {
        $this->addShelf(5, 'Broken', 7);
        $this->addShelf(6, 'Gone', 8);
        $this->addShelf(7, 'Without RanobeDB', ranobedbId: 9);
        $this->addShelf(8, 'Mine', 84752);
        $this->answers['/v1/series/7'] = new MockResponse('', ['http_code' => 500]);
        $this->answers['/v1/series/8'] = new MockResponse('', ['http_code' => 404]);
        $this->ranobeDb['/series/9'] = new MockResponse('', ['http_code' => 500]);

        $this->refresher()->start($this->library);
        $run = $this->refresher()->run($this->library);

        $this->assertSame(['completed', 4, 4], $this->state());
        $this->assertSame([
            ['path' => 'Broken', 'library_id' => 3, 'shelf_id' => 5, 'error' => 'MangaBaka answered with an error.'],
            ['path' => 'Gone', 'library_id' => 3, 'shelf_id' => 6, 'error' => 'MangaBaka does not have this series.'],
            ['path' => 'Without RanobeDB', 'library_id' => 3, 'shelf_id' => 7, 'error' => 'RanobeDB does not answer: try again later.'],
        ], $run['errors']);
        $this->assertSame([], $run['unmatched']);
        $this->assertArrayNotHasKey(7, $this->metadata, 'It is looked for again');
        $this->assertSame(2006, $this->metadata[8]->getYear());
    }

    public function testAnErrorOnARelatedSeriesIsOneOfTheShelfWhichIsRefreshed(): void
    {
        $shelf = $this->addShelf(5, 'Spice and Wolf');
        $this->ranobeDb['/series/6039'] = new MockResponse('', ['http_code' => 500]);

        $this->refresher()->start($this->library);
        $run = $this->refresher()->run($this->library);

        $this->assertSame([84752, [677]], [$shelf->getMangabakaId(), array_column(self::seriesOf($shelf), 0)]);
        $this->assertSame([['path' => 'Spice and Wolf', 'library_id' => 3, 'shelf_id' => 5, 'error' => 'RanobeDB answered with an error for one of its series.']], $run['errors']);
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
    public function testMangaBakaIsNotAskedAgain(MockResponse $answer): void
    {
        $this->addShelf(5, 'A');
        $this->addShelf(6, 'B');
        $this->answers = ['/' => $answer];
        $this->refresher()->startNew($this->library);

        $run = $this->refresher()->run($this->library);

        $this->assertCount(1, $this->asked);
        $this->assertSame(['failed', 0, 'MangaBaka cannot be reached: try again later.', []], [$run['status'], $run['processed'], $run['error'], $run['work']]);
        $this->assertSame([[self::COMMAND], 0], [$this->queued, $this->told]);
        $this->refresher()->startNew($this->library);
        $this->assertSame(['queued', 2, 0], $this->state(), 'The next night looks for both');
    }

    public function testRanobeDbIsNotAskedAgain(): void
    {
        $this->addShelf(5, 'Matched', 84752);
        $this->addShelf(6, 'A', ranobedbId: 9);
        $this->addShelf(7, 'B', ranobedbId: 9);
        $this->ranobeDb['/series/9'] = new MockResponse('', ['error' => 'Host unreachable']);
        $this->refresher()->start($this->library);

        $run = $this->refresher()->run($this->library);

        $this->assertSame(['failed', 1, 'RanobeDB cannot be reached: try again later.', [], []], [$run['status'], $run['processed'], $run['error'], $run['errors'], $run['work']]);
        $this->assertSame([[self::COMMAND], 1], [$this->queued, $this->told], 'The pages are told of the first one');
        $this->assertSame([5], array_keys($this->metadata), 'The next night looks for the other ones');
    }

    public function testANameThatIsTakenInTheSameMoment(): void
    {
        $this->addShelf(5, 'Folder', 84752);
        $this->addShelf(6, 'Another', 85198);
        $this->refresher()->start($this->library);

        $run = $this->refresher(static fn () => throw new \RuntimeException('Duplicate entry'))->run($this->library);

        $this->assertSame(['It could not be saved: the reason is in the log of the site.'], array_column($run['errors'], 'error'));
        $this->assertSame([['queued', 2, 1], [self::COMMAND, self::COMMAND]], [$this->state(), $this->queued], 'Doctrine closed its manager: the next run has a new one');

        $this->isClosed = false;
        $this->refresher()->run($this->library);
        $this->assertSame(['completed', 2, 2], $this->state());
    }

    public function testTheCommand(): void
    {
        $this->addShelf(5, 'Broken', 7);
        $this->answers['/v1/series/7'] = new MockResponse('', ['http_code' => 500]);
        $libraries = $this->createStub(LibraryRepository::class);
        $libraries->method('find')->willReturnCallback(fn (int $id): ?Library => $id === 3 ? $this->library : null);
        $execute = function (string $library) use ($libraries): array {
            $tester = new CommandTester(new BooksShelvesRefreshCommand($libraries, $this->refresher()));

            return [$tester->execute(['library' => $library]), $tester->getDisplay()];
        };

        [$code, $display] = $execute('3');
        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString('Nothing is queued', $display);

        $this->refresher()->start($this->library);
        [$code, $display] = $execute('3');
        $this->assertSame(Command::SUCCESS, $code, 'Or the queue would run it again');
        $this->assertStringContainsString('1 of 1 shelves done, 0 not matched, 1 error(s).', $display);

        $this->refresher()->start($this->library);
        $this->answers = ['/' => new MockResponse('', ['error' => 'Host unreachable'])];
        $this->assertSame(Command::FAILURE, $execute('3')[0]);
        [$code, $display] = $execute('4');
        $this->assertSame(Command::FAILURE, $code);
        $this->assertStringContainsString('Library 4 not found.', $display);
    }

    /**
     * @return array{string, int, int} status, total, processed
     */
    private function state(): array
    {
        $run = $this->progress->of($this->library)->get();
        $this->assertNotNull($run);

        return [$run['status'], $run['total'], $run['processed']];
    }

    /**
     * @param ?\Closure $refuse what the database says when a shelf is saved: it closes the entity manager
     */
    private function refresher(?\Closure $refuse = null): ShelfMetadataRefresher
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturnCallback(fn (): bool => !$this->isClosed);
        $repository = $this->metadataRepository();
        $repository->method('findShelfIds')->willReturnCallback(fn (Library $library, ?int $id): array => $this->presentIds(static fn (int $shelf): bool => $id === null || $shelf === $id));
        $repository->method('findUntriedIds')->willReturnCallback(fn (): array => $this->presentIds(fn (int $id): bool => $this->shelves[$id]->getMangabakaId() === null && ($this->metadata[$id] ?? null)?->getMatchTried() === null));
        $publisher = $this->createStub(BookUpdatePublisher::class);
        $publisher->method('library')->willReturnCallback(function (): void {
            ++$this->told;
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (RunCommandMessage $message, array $stamps): Envelope {
            $this->assertSame(['library_async'], $stamps[0]->getTransportNames());
            $this->queued[] = $message->input;

            return new Envelope($message);
        });
        $runner = new BookWorkRunner($this->createStub(BookMetadataUpdater::class), $publisher, $this->createStub(CoverWarmup::class), $entityManager, $bus, $this->clock);
        $updater = $refuse === null ? $this->updater() : $this->updater(function () use ($refuse): void {
            $this->isClosed = true;
            $refuse();
        });

        return new ShelfMetadataRefresher($this->progress, $this->shelfRepository(), $repository, $this->matcher(), $updater, $runner, $publisher, $entityManager, $this->clock);
    }

    /**
     * @param \Closure(int): bool $matches
     *
     * @return list<int>
     */
    private function presentIds(\Closure $matches): array
    {
        return array_values(array_filter(array_keys($this->shelves), fn (int $id): bool => !$this->shelves[$id]->isMissing() && $matches($id)));
    }
}
