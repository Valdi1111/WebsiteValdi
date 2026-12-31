<?php

namespace App\Tests\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\Release\NewVolumeFinder;
use App\BooksBundle\Service\Release\RanobeDbClient;
use App\BooksBundle\Service\Release\ReleaseChecker;
use App\BooksBundle\Service\Release\ReleaseCheckProgress;
use App\BooksBundle\Service\Release\ShelfReleaseUpdater;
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
    private const string SERIES = '{"books": [{"title": "Vol. 2", "book_type": "main", "sort_order": 1, "c_release_dates": {"en": 20200101}}]}';
    private const array VOLUMES = [['title' => 'Vol. 2', 'date' => 20200101]];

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
        $old = [['title' => 'Old', 'date' => 20190101]];
        $broken = $this->shelf(1, 'Broken')->setRanobedbId(7)->setReleases($old);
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

        $this->assertSame($old, $broken->getReleases(), 'An error keeps what was there');
        $this->assertSame(self::VOLUMES, $linked->getReleases());
        $this->assertSame([2405, self::VOLUMES], [$found->getRanobedbId(), $found->getReleases()]);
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
        $books->method('findByShelf')->willReturnCallback(static fn (Shelf $shelf): array => [new Book()->setUrl("/{$shelf->getName()}/Vol. 1.epub")]);

        return new ReleaseChecker($repository, $books, new ShelfReleaseUpdater(new RanobeDbClient($httpClient, new MockClock())), new NewVolumeFinder(new MockClock('2026-12-26')), $this->progress, $this->createStub(EntityManagerInterface::class));
    }
}
