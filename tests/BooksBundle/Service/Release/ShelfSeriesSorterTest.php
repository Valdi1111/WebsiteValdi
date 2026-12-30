<?php

namespace App\Tests\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfSeries;
use App\BooksBundle\Model\RanobeDbSeries;
use App\BooksBundle\Model\SortedSeries;
use App\BooksBundle\Service\Release\NewVolumeFinder;
use App\BooksBundle\Service\Release\RanobeDbClient;
use App\BooksBundle\Service\Release\ShelfSeriesSorter;
use App\Tests\BooksBundle\ShelfSeriesTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * To which series of the shelf each book belongs, by its title and its path, and what each series has of its volumes.
 */
class ShelfSeriesSorterTest extends TestCase
{
    use ShelfSeriesTestTrait;

    private Shelf $shelf;

    protected function setUp(): void
    {
        $this->shelf = new Shelf()->setName('Spice and Wolf')->setPath('/Spice and Wolf');
    }

    /**
     * @return iterable<string, array{?string, string, ?int, ?int}> the title and the path of a book below the shelf, its
     *         series, and its volume there: the place in the series
     */
    public static function books(): iterable
    {
        yield 'the title of a volume' => ['Spice and Wolf, Vol. 2', '2.epub', 677, 2];
        yield 'written in another way' => ['SPICE AND WOLF - VOL. 2 (Light Novel)', '2.epub', 677, 2];
        yield 'the title of a volume of the other series, which has the words of both' => ['Wolf & Parchment: New Theory Spice & Wolf, Vol. 1', '1.epub', 6039, 1];
        yield 'its number' => ['Spice and Wolf Volume 1: The Merchant', '1.epub', 677, 1];
        yield 'the title with the most words' => ['Wolf & Parchment (Premium) Volume 2', '2.epub', 6039, 2];
        yield 'only the file name says it' => [null, 'Side/Wolf and Parchment - LN 01.epub', 6039, 1];
        yield 'only the sub-folder says it' => ['Volume 2', 'Wolf & Parchment/LN 02.epub', 6039, 2];
        yield 'half in the title and half in the path' => ['Parchment, Vol. 2', 'Wolf/2.epub', 6039, 2];
        yield 'a title in another language' => ['Ookami to Koushinryou Volume 1', '1.epub', 677, 1];
        yield 'a translation of a volume that is only in Japanese' => ['Spice and Wolf Volume 25', '25.epub', 677, 25];
        yield 'the title of a volume in Japanese' => ['狼と香辛料XXV Spring LogVIII', '25.epub', 677, 25];
        yield 'a volume that is not in the series' => ['Spice and Wolf, Vol. 2.5', '2.5.epub', 677, null];
        yield 'no number' => ['Spice and Wolf: Short Stories', 'Stories.epub', 677, null];
        yield 'only the folder of the shelf has the name' => ['Volume 1', 'LN 01.epub', null, null];
        yield 'some of the words' => ['Spice of Life, Vol. 1', '1.epub', null, null];
    }

    #[DataProvider('books')]
    public function testTheSeriesAndTheVolumeOfABook(?string $title, string $path, ?int $series, ?int $volume): void
    {
        $this->recordedSeries();

        $found = array_find($this->sort([[$title, $path]]), static fn (SortedSeries $row): bool => $row->bookIds === [1]);

        $this->assertSame([$series, $volume === null ? 0 : 1], [$found?->series->getRanobedbId(), $found->owned ?? 0]);
        if ($volume !== null) {
            $other = array_find($found->series->getVolumes(), static fn (array $row): bool => $row['place'] === $volume)['title'];
            $this->assertSame(1, max(array_column($this->sort([[$title, $path], [$other, 'other.epub']]), 'owned')), 'With another book of that volume there is still one');
        }
    }

    public function testHowMuchOfASeriesIsThere(): void
    {
        self::addSeries($this->shelf, 1, 'Saga', ['Saga, Vol. 1' => 20200101, 'Saga, Vol. 2' => 20210101, 'Saga, Vol. 3' => 20270101, 'Saga, Vol. 4' => 20270201, '第五巻' => null, '第六巻' => null]);
        self::addSeries($this->shelf, 2, 'Fanbook', ['Fanbook 1' => null, 'Fanbook 2' => null], 'side story');
        self::addSeries($this->shelf, 3, 'Another', ['Another, Vol. 1' => 20200101, 'Another, Vol. 2' => 20270101], 'side story');
        self::addSeries($this->shelf, 4, 'Taken away', ['Taken away, Vol. 1' => 20200101], 'side story')->setHidden(true);

        $sorted = $this->sort([
            ['Saga, Vol. 5', 'a.epub'], ['Saga, Vol. 1', 'b.epub'], ['Saga, Vol. 1', 'c.epub'], ['Saga: Tales', 'd.epub'], ['Fanbook 1', 'e.epub'], ['Taken away, Vol. 1', 'f.epub'],
        ]);

        $this->assertSame([
            // Two editions are one volume. The fan translation of the fifth one counts, the third one is still to come
            [1, [2, 3, 1, 4], 2, 3],
            [2, [5], 1, 1],
            [3, [], 0, 1],
        ], array_map(static fn (SortedSeries $row): array => [$row->series->getRanobedbId(), $row->bookIds, $row->owned, $row->total], $sorted));
    }

    public function testTheNewVolumesAreTheOnesOfTheSeriesThatAreThere(): void
    {
        self::addSeries($this->shelf, 1, 'Saga', ['Saga, Vol. 1' => 20200101, 'Saga, Vol. 2' => 20210101, 'Saga, Vol. 3' => 20270101]);
        self::addSeries($this->shelf, 2, 'Saga: Side Story', ['Saga: Side Story, Vol. 7' => 20200101, 'Saga: Side Story, Vol. 8' => 20210101], 'side story');
        self::addSeries($this->shelf, 3, 'Saga: Prequel', ['Saga: Prequel, Vol. 1' => 20200101], 'prequel');

        $sorted = $this->sort([['Saga, Vol. 1', '1.epub'], ['Saga: Side Story, Vol. 7', '7.epub']]);

        $this->assertSame([['Saga, Vol. 2'], ['Saga: Side Story, Vol. 8'], []], array_map(static fn (SortedSeries $row): array => array_column($row->newVolumes, 'title'), $sorted), 'The number of the side story does not hide the ones of the main series');
        $this->assertSame([['Saga, Vol. 3'], [], []], array_map(static fn (SortedSeries $row): array => array_column($row->upcomingVolumes, 'title'), $sorted));
    }

    public function testShortStoriesDoNotTakeTheNumberOfTheVolumeAfterThem(): void
    {
        self::addSeries($this->shelf, 1, 'Saga', ['Saga: Volume 1' => 20200101, 'Saga: Short Stories' => 20200201, 'Saga: Volume 2' => 20200301]);

        $this->assertSame([1, 2, 3], $this->sort([['Saga Volume 1', '1.epub'], ['Saga: Short Stories', '2.epub'], ['Saga Volume 2', '3.epub']])[0]->bookIds);
        $this->assertSame(2, $this->sort([['Saga: Short Stories', '2.epub'], ['Saga Volume 2', '3.epub']])[0]->owned);
    }

    public function testATitleWithoutItsSubtitleIsEnoughForTheMainSeriesOnly(): void
    {
        self::addSeries($this->shelf, 1, 'Saga: The Long Road', ['Saga: The Long Road, Vol. 1' => 20200101]);
        self::addSeries($this->shelf, 2, 'Tale: The Short Road', ['Tale: The Short Road, Vol. 1' => 20200101], 'side story');

        $this->assertSame([[1], []], array_column($this->sort([['Saga Volume 1', '1.epub'], ['Tale Volume 1', '2.epub']]), 'bookIds'));
    }

    public function testATitleWithOnlyCommonWordsTellsNothing(): void
    {
        self::addSeries($this->shelf, 1, 'Saga')->fill(new RanobeDbSeries(1, 'Saga', 'Saga', ['Saga', 'The Light Novel', '!!!'], null, []));

        $this->assertSame([], $this->sort([['The Tale: Light Novel, Vol. 1', '1.epub']])[0]->bookIds);
    }

    public function testAShelfWithoutSeries(): void
    {
        $this->assertSame([], $this->sort([['Saga, Vol. 1', '1.epub']]));
    }

    public function testTheBookOfTheCover(): void
    {
        self::addSeries($this->shelf, 1, 'Saga', ['Saga, Vol. 1' => 20200101, 'Saga, Vol. 2' => 20200201]);
        self::addSeries($this->shelf, 2, 'Fanbook', ['Fanbook 1' => 20200101], 'side story');
        $sorted = $this->sort([['Fanbook 1', 'a.epub'], ['Saga, Vol. 2', 'b.epub'], ['Saga, Vol. 1', 'c.epub'], ['Tale', 'd.epub']]);

        $this->assertSame(3, ShelfSeriesSorter::findCoverBook($sorted, [1 => true, 2 => true, 3 => true, 4 => true]), 'The first volume, wherever it is');
        $this->assertSame(2, ShelfSeriesSorter::findCoverBook($sorted, [1 => true, 2 => true, 3 => false, 4 => true]));
        $this->assertSame(1, ShelfSeriesSorter::findCoverBook($sorted, [1 => true, 2 => null, 3 => false, 4 => true]), 'The first book');
        $this->assertSame(4, ShelfSeriesSorter::findCoverBook([], [1 => false, 4 => true]));
        $this->assertNull(ShelfSeriesSorter::findCoverBook($sorted, [1 => false]));
    }

    private function recordedSeries(): void
    {
        foreach ([677 => ShelfSeries::MAIN, 6039 => 'spin-off'] as $id => $relation) {
            $answer = new MockResponse((string) file_get_contents(__DIR__ . "/../../Fixtures/ranobedb/series-$id.json"));
            $this->shelf->addSeries($id)->fill(new RanobeDbClient(new MockHttpClient($answer), new MockClock())->getSeries($id))->setRelation($relation);
        }
    }

    /**
     * @param list<array{?string, string}> $books the title and the path below the shelf; the ids are 1, 2...
     *
     * @return list<SortedSeries>
     */
    private function sort(array $books): array
    {
        return new ShelfSeriesSorter(new NewVolumeFinder(new MockClock('2026-12-31')))->sort($this->shelf, array_map(static fn (int $index, array $book): array => [
            'id' => $index + 1, 'title' => $book[0], 'url' => "/Spice and Wolf/$book[1]",
        ], array_keys($books), $books));
    }
}
