<?php

namespace App\Tests\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\ShelfRepository;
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
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * A check of a library, from the queue to its end: the shelves linked by name and filled, the ones without a series or
 * whose series cannot be read listed, a shelf deleted meanwhile skipped, a site that cannot be reached asked only once,
 * and every step in the cache and on the topic of the library.
 */
class ReleaseCheckerTest extends TestCase
{
    private const int LIBRARY = 3;
    private const string SERIES = '{"books": [{"title": "Vol. 1", "book_type": "main", "sort_order": 1, "c_release_dates": {"en": 20200101}}]}';
    private const array VOLUMES = [['title' => 'Vol. 1', 'date' => 20200101]];

    private int $requests = 0;

    /** @var list<Update> */
    private array $updates = [];
    private ReleaseCheckProgress $progress;

    protected function setUp(): void
    {
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(function (Update $update): string {
            $this->updates[] = $update;

            return 'id';
        });
        $this->progress = new ReleaseCheckProgress(new ArrayAdapter(), $hub);
    }

    public function testEveryShelfOfTheLibrary(): void
    {
        $old = [['title' => 'Old', 'date' => 20190101]];
        $broken = $this->shelf(1, 'Broken')->setRanobedbId(7)->setReleases($old);
        $deleted = $this->shelf(2, 'Deleted');
        $linked = $this->shelf(3, 'Linked')->setRanobedbId(8);
        $found = $this->shelf(4, 'Overlord');
        $unknown = $this->shelf(5, 'World End');
        $queued = $this->progress->queue(self::LIBRARY);

        $check = $this->checker([$broken, $deleted, $linked, $found, $unknown], [
            new MockResponse('', ['http_code' => 500]),
            new MockResponse(self::SERIES),
            new MockResponse('{"series": [{"id": 2405, "title": "Overlord"}]}'),
            new MockResponse(self::SERIES),
            new MockResponse('{"series": [{"id": 1, "title": "Another World"}]}'),
        ], deleted: 2)->check(self::LIBRARY);

        $this->assertSame($old, $broken->getReleases(), 'An error keeps what was there');
        $this->assertSame(self::VOLUMES, $linked->getReleases());
        $this->assertSame([2405, self::VOLUMES], [$found->getRanobedbId(), $found->getReleases()]);
        $this->assertNull($unknown->getRanobedbId());

        $this->assertEquals([
            'id' => $queued['id'],
            'library' => self::LIBRARY,
            'status' => 'completed',
            'total' => 5,
            'processed' => 5,
            'unlinked' => [['id' => 5, 'name' => 'World End']],
            'errors' => [['id' => 1, 'name' => 'Broken']],
            'error' => null,
        ], $check, 'The check that was waiting goes on');
        $this->assertSame($check, $this->progress->get(self::LIBRARY));

        $published = array_map(static fn (Update $update): array => json_decode($update->getData(), true), $this->updates);
        $this->assertSame(['queued 0', 'running 0', 'running 1', 'running 2', 'running 3', 'running 4', 'running 5', 'completed 5'], array_map(static fn (array $data): string => $data['check']['status'] . ' ' . $data['check']['processed'], $published));
        $this->assertSame(['releases:progress'], array_values(array_unique(array_column($published, 'action'))));
        $this->assertSame(['https://books.valdi.ovh/libraries/3/all', 'https://books.valdi.ovh/libraries'], $this->updates[0]->getTopics());
        $this->assertTrue($this->updates[0]->isPrivate());
    }

    public function testAnUnreachableSiteIsAskedOnce(): void
    {
        $check = $this->checker([$this->shelf(1, 'A')->setRanobedbId(1), $this->shelf(2, 'B')->setRanobedbId(2)], [new MockResponse('', ['error' => 'Host unreachable'])])->check(self::LIBRARY);

        $this->assertSame(1, $this->requests);
        $this->assertSame(['failed', 0, 'RanobeDB cannot be reached: try again later.'], [$check['status'], $check['processed'], $check['error']]);
        $this->assertFalse(ReleaseCheckProgress::isActive($this->progress->get(self::LIBRARY)), 'Another one can start');
    }

    public function testACheckNobodyQueuedIsANewOne(): void
    {
        $checker = $this->checker([], []);
        $first = $checker->check(self::LIBRARY);

        $this->assertNotSame($first['id'], $checker->check(self::LIBRARY)['id']);
    }

    public function testAHubThatIsDownDoesNotStopTheCheck(): void
    {
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willThrowException(new \RuntimeException('Hub down'));
        $this->progress = new ReleaseCheckProgress(new ArrayAdapter(), $hub);

        $this->assertSame('completed', $this->checker([$this->shelf(1, 'A')->setRanobedbId(1)], [new MockResponse(self::SERIES)])->check(self::LIBRARY)['status']);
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

        return new ReleaseChecker($repository, new ShelfReleaseUpdater(new RanobeDbClient($httpClient, new MockClock())), $this->progress, $this->createStub(EntityManagerInterface::class));
    }
}
