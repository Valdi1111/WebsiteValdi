<?php

namespace App\Tests\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\Release\NewVolumeFinder;
use App\BooksBundle\Service\Release\RanobeDbClient;
use App\BooksBundle\Service\Release\ReleaseChecker;
use App\BooksBundle\Service\Release\ReleaseCheckProgress;
use App\BooksBundle\Service\Release\ShelfReleaseUpdater;
use App\BooksBundle\Service\Release\ShelfSeriesSorter;
use App\Tests\BooksBundle\ShelfSeriesTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A check of a library, from the queue to its end: the shelves linked by name and filled, the ones without a series or
 * whose series cannot be read listed, the ones with new volumes counted, a shelf deleted meanwhile skipped, and a site
 * that cannot be reached asked only once. OperationsInThePanelTest covers what the panel says of it.
 */
class ReleaseCheckerTest extends TestCase
{
    use ShelfSeriesTestTrait;

    private const string SERIES = '{"title": "Saga", "books": [{"title": "Saga, Vol. 2", "book_type": "main", "sort_order": 1, "c_release_dates": {"en": 20200101}}]}';

    private int $requests = 0;

    private Library $library;
    private ReleaseCheckProgress $progress;

    protected function setUp(): void
    {
        $this->library = new Library()->setName('Novels');
        new \ReflectionProperty(Library::class, 'id')->setValue($this->library, 3);
        $this->progress = new ReleaseCheckProgress(new ArrayAdapter());
    }

    public function testEveryShelfOfTheLibrary(): void
    {
        $broken = $this->shelf(1, 'Broken');
        self::addSeries($broken, 7, 'Broken', ['Old' => 20190101]);
        $deleted = $this->shelf(2, 'Deleted');
        $linked = $this->shelf(3, 'Linked')->setRanobedbId(8);
        $found = $this->shelf(4, 'Overlord');
        $unknown = $this->shelf(5, 'World End');
        $queued = $this->progress->of($this->library)->queue();

        $check = $this->checker([$broken, $deleted, $linked, $found, $unknown], [
            new MockResponse('', ['http_code' => 500]),
            new MockResponse(self::SERIES),
            new MockResponse('{"series": [{"id": 2405, "title": "Overlord"}]}'),
            new MockResponse(self::SERIES),
            new MockResponse('{"series": [{"id": 1, "title": "Another World"}]}'),
        ], deleted: 2)->check($this->library);

        $this->assertSame([[7, 'main', ['Old']]], self::seriesOf($broken), 'An error keeps what was there');
        $this->assertSame([[8, 'main', ['Saga, Vol. 2']]], self::seriesOf($linked));
        $this->assertSame([2405, [[2405, 'main', ['Saga, Vol. 2']]]], [$found->getRanobedbId(), self::seriesOf($found)]);
        $this->assertNull($unknown->getRanobedbId());

        $this->assertEquals([
            'id' => $queued['id'],
            'status' => 'completed',
            'total' => 5,
            'processed' => 5,
            'with_new' => 2,
            'unlinked' => [['id' => 5, 'name' => 'World End']],
            'errors' => [['id' => 1, 'name' => 'Broken']],
            'error' => null,
        ], array_diff_key($check, ['queued_at' => true, 'started_at' => true, 'ended_at' => true]), 'The check that was waiting goes on');
        $this->assertSame($check, $this->progress->of($this->library)->get());
    }

    public function testAnErrorOnARelatedSeriesIsOneOfTheShelf(): void
    {
        $shelf = $this->shelf(1, 'Saga')->setRanobedbId(1);
        self::addSeries($shelf, 2, 'Added', relation: null);

        $check = $this->checker([$shelf], [new MockResponse(self::SERIES), new MockResponse('', ['http_code' => 500])])->check($this->library);

        $this->assertSame([[['id' => 1, 'name' => 'Saga']], 1, 'completed'], [$check['errors'], $check['with_new'], $check['status']]);
    }

    public function testAnUnreachableSiteIsAskedOnce(): void
    {
        $check = $this->checker([$this->shelf(1, 'A')->setRanobedbId(1), $this->shelf(2, 'B')->setRanobedbId(2)], [new MockResponse('', ['error' => 'Host unreachable'])])->check($this->library);

        $this->assertSame(1, $this->requests);
        $this->assertSame(['failed', 0, 'RanobeDB cannot be reached: try again later.'], [$check['status'], $check['processed'], $check['error']]);
        $this->assertFalse($this->progress->of($this->library)->isActive(), 'Another one can start');
    }

    public function testACheckNobodyQueuedIsANewOne(): void
    {
        $checker = $this->checker([], []);
        $first = $checker->check($this->library);

        $this->assertNotSame($first['id'], $checker->check($this->library)['id']);
    }

    private function shelf(int $id, string $name): Shelf
    {
        $shelf = (new Shelf())->setName($name);
        (new \ReflectionProperty(Shelf::class, 'id'))->setValue($shelf, $id);

        return $shelf;
    }

    /**
     * @param list<Shelf> $shelves
     * @param list<MockResponse> $answers
     * @param int|null $deleted id of a shelf that is gone when its turn comes
     */
    private function checker(array $shelves, array $answers, ?int $deleted = null): ReleaseChecker
    {
        $repository = $this->createStub(ShelfRepository::class);
        $repository->method('findBy')->willReturn($shelves);
        $repository->method('find')->willReturnCallback(static fn (int $id): ?Shelf => $id === $deleted ? null : array_find($shelves, static fn (Shelf $shelf): bool => $shelf->getId() === $id));
        $httpClient = new MockHttpClient(function () use (&$answers): MockResponse {
            ++$this->requests;

            return array_shift($answers) ?? $this->fail('A request more than expected');
        });

        // Each shelf has its first volume
        $books = $this->createStub(BookRepository::class);
        $books->method('findByShelf')->willReturnCallback(static fn (Shelf $shelf): array => [new Book()->setUrl("/{$shelf->getName()}/Saga, Vol. 1.epub")]);

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $updater = new ShelfReleaseUpdater(new RanobeDbClient($httpClient, new MockClock()), $this->createConfiguredStub(ShelfMetadataRepository::class, ['reload' => true]), $entityManager);

        return new ReleaseChecker($repository, $books, $updater, new ShelfSeriesSorter(new NewVolumeFinder(new MockClock('2026-12-26'))), $this->progress, $entityManager);
    }
}
