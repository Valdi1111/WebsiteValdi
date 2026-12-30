<?php

namespace App\Tests\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfSeries;
use App\BooksBundle\Model\ShelfReading;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Service\Release\RanobeDbClient;
use App\BooksBundle\Service\Release\ShelfReleaseUpdater;
use App\Tests\BooksBundle\ShelfSeriesTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Which series of RanobeDB a shelf gets: the main one, the ones related to it, and the ones that an admin added. What an
 * admin does while they are read stays.
 */
class ShelfReleaseUpdaterTest extends TestCase
{
    use ShelfSeriesTestTrait;

    private Shelf $shelf;

    /** @var array<int, MockResponse> the answers of RanobeDB, by the id of the series */
    private array $answers;

    /** @var list<int> the series that were asked for */
    private array $asked = [];

    /** What an admin does while the last series is read */
    private ?\Closure $meanwhile = null;

    private bool $isDeleted = false;
    private int $flushes = 0;

    protected function setUp(): void
    {
        $this->shelf = new Shelf()->setName('Spice and Wolf')->setPath('/Spice and Wolf')->setRanobedbId(677);
        $this->answers = [677 => self::recorded(677), 6039 => self::recorded(6039)];
    }

    public function testTheRelatedSeriesAfterTheMainOne(): void
    {
        $reading = $this->refresh();

        $this->assertSame([677, 6039], $this->asked);
        $this->assertSame([
            [677, 'main', ['Spice and Wolf, Vol. 1', 'Spice and Wolf, Vol. 2', '狼と香辛料XXV Spring LogVIII']],
            [6039, 'spin-off', ['Wolf & Parchment: New Theory Spice & Wolf, Vol. 1', 'Wolf & Parchment: New Theory Spice & Wolf, Vol. 2', '新説 狼と香辛料 狼と羊皮紙XIII 羊たちの宴<下>']],
        ], self::seriesOf($this->shelf));
        [$main, $related] = $this->shelf->getSeries();
        $this->assertSame([[null, 0], ['completed', 1]], [[$main->getStatus(), $main->getPosition()], [$related->getStatus(), $related->getPosition()]]);
        $this->assertSame([677, false, 1], [$reading->certain()?->id, $reading->hasErrors, $this->flushes]);

        $this->refresh();
        $this->assertSame([677, 6039], $this->ids(), 'The same rows are used again');
        $this->assertSame([$main, $related], $this->shelf->getSeries());
    }

    public function testTheSeriesOfAnotherSagaAreNotRead(): void
    {
        $this->shelf->setName('Wolf')->setPath('/Wolf');
        self::addSeries($this->shelf, 677, 'Spice and Wolf');
        self::addSeries($this->shelf, 6039, 'Wolf & Parchment', relation: 'spin-off');

        $reading = $this->refresh();

        $this->assertSame([[677], [677], null], [$this->asked, $this->ids(), $reading->certain()]);

        $this->shelf->setRanobedbManual(true);
        $this->refresh();
        $this->assertSame([677, 6039], $this->ids(), 'An admin chose this one');
    }

    public function testTheOnesThatAnAdminAddedOrTookAway(): void
    {
        $this->answers[677] = self::answer(677, 'Spice and Wolf', [6039 => 'spin-off', 7 => 'prequel', 8 => 'sequel']);
        $this->answers += [7 => self::answer(7, 'Prequel'), 8 => self::answer(8, 'Sequel'), 9 => self::answer(9, 'Added')];
        self::addSeries($this->shelf, 677, 'Spice and Wolf');
        self::addSeries($this->shelf, 6039, 'Wolf & Parchment', relation: 'spin-off')->setHidden(true);
        self::addSeries($this->shelf, 5, 'Not related any more', relation: 'side story');
        self::addSeries($this->shelf, 4, 'Nor this one, which was hidden', relation: 'side story')->setHidden(true);
        self::addSeries($this->shelf, 9, 'Its old title', relation: null);
        self::addSeries($this->shelf, 8, 'Before RanobeDB related it', relation: null);

        $this->refresh();

        $this->assertSame([677, 7, 8, 9], $this->asked, 'Not the hidden one');
        $this->assertSame([[677, 'main'], [6039, 'spin-off'], [7, 'prequel'], [9, null], [8, null]], array_map(static fn (ShelfSeries $series): array => [$series->getRanobedbId(), $series->getRelation()], $this->shelf->getSeries()));
        $this->assertSame([true, 'Added', 'Sequel'], [$this->shelf->findSeries(6039)->isHidden(), $this->shelf->findSeries(9)->getTitle(), $this->shelf->findSeries(8)->getTitle()]);
    }

    public function testAnErrorOnARelatedSeriesLeavesItAsItWas(): void
    {
        self::addSeries($this->shelf, 6039, 'Wolf & Parchment', ['Vol. 1' => 20200101], 'spin-off');
        $this->answers[6039] = new MockResponse('', ['http_code' => 500]);

        $this->assertTrue($this->refresh()->hasErrors);
        $this->assertSame([[677, 3], [6039, 1]], array_map(static fn (ShelfSeries $series): array => [$series->getRanobedbId(), count($series->getVolumes())], $this->shelf->getSeries()));

        $this->answers[6039] = new MockResponse('', ['error' => 'Host unreachable']);
        $this->expectException(TransportExceptionInterface::class);
        $this->refresh();
    }

    public function testWhatAnAdminDoesMeanwhile(): void
    {
        self::addSeries($this->shelf, 9, 'Added', relation: null);
        self::addSeries($this->shelf, 6039, 'Wolf & Parchment', relation: 'spin-off');
        $this->answers += [9 => self::answer(9, 'Added'), 10 => self::answer(10, 'Another')];
        $this->meanwhile = function (): void {
            $this->shelf->findSeries(6039)->setHidden(true);
            $this->shelf->removeSeries($this->shelf->findSeries(9));
            self::addSeries($this->shelf, 10, 'Another', relation: null);
        };

        $this->refresh();

        $this->assertSame([677, 6039, 10], $this->ids());
        $this->assertTrue($this->shelf->findSeries(6039)->isHidden());

        $this->meanwhile = fn () => $this->shelf->setRanobedbId(1);
        $this->assertFalse($this->refresh());
        $this->shelf->setRanobedbId(677);
        $this->meanwhile = fn () => $this->isDeleted = true;
        $this->assertFalse($this->refresh());
        $this->assertSame(1, $this->flushes);
    }

    public function testAnAddedSeriesThatBecomesTheMainOne(): void
    {
        self::addSeries($this->shelf, 677, 'Spice and Wolf');
        self::addSeries($this->shelf, 7, 'Prequel', relation: 'prequel');
        self::addSeries($this->shelf, 6039, 'Wolf & Parchment', relation: null);

        $this->shelf->setRanobedbId(6039);
        $this->assertSame(6039, $this->updater()->update($this->shelf)?->id);
        $this->assertSame([[6039], [6039]], [$this->ids(), $this->asked], 'The worker reads the related ones');

        $this->shelf->setRanobedbId(677);
        $this->updater()->update($this->shelf);
        $this->assertSame([[677, true, false], [6039, false, true]], array_map(static fn (ShelfSeries $series): array => [$series->getRanobedbId(), $series->isMain(), $series->isManual()], $this->shelf->getSeries()), 'It is again one that an admin added');
        $this->assertSame(0, $this->flushes);
    }

    public function testASeriesThatRanobeDbDoesNotHaveAnyMore(): void
    {
        self::addSeries($this->shelf, 677, 'Spice and Wolf');
        self::addSeries($this->shelf, 6039, 'Wolf & Parchment', relation: 'spin-off');
        self::addSeries($this->shelf, 9, 'Added', relation: null);
        $this->answers = [677 => new MockResponse('', ['http_code' => 404]), 9 => new MockResponse('', ['http_code' => 404])];

        $this->assertNull($this->refresh()->main);
        $this->assertSame([9], $this->ids());
        $this->assertSame(677, $this->shelf->getRanobedbId());
    }

    /**
     * @param array<int, string> $related the relation of the other ones, by id
     */
    private static function answer(int $id, string $title, array $related = []): JsonMockResponse
    {
        return new JsonMockResponse(['series' => ['id' => $id, 'lang' => 'en', 'title' => $title, 'books' => [], 'child_series' => array_map(static fn (int $other, string $relation): array => ['id' => $other, 'relation_type' => $relation], array_keys($related), $related)]]);
    }

    private static function recorded(int $id): MockResponse
    {
        return new MockResponse((string) file_get_contents(__DIR__ . "/../../Fixtures/ranobedb/series-$id.json"));
    }

    /**
     * @return list<int>
     */
    private function ids(): array
    {
        return array_map(static fn (ShelfSeries $series): int => $series->getRanobedbId(), $this->shelf->getSeries());
    }

    private function refresh(): ShelfReading|false
    {
        return $this->updater()->refresh($this->shelf);
    }

    private function updater(): ShelfReleaseUpdater
    {
        $this->asked = [];
        $client = new RanobeDbClient(new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->asked[] = $id = (int) basename($url);

            return clone ($this->answers[$id] ?? $this->fail("A request more than expected: $url"));
        }), new MockClock());
        $repository = $this->createStub(ShelfMetadataRepository::class);
        $repository->method('reload')->willReturnCallback(function (): bool {
            $this->meanwhile?->__invoke();
            $this->meanwhile = null;

            return !$this->isDeleted;
        });
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('flush')->willReturnCallback(function (): void {
            ++$this->flushes;
        });

        return new ShelfReleaseUpdater($client, $repository, $entityManager);
    }
}
