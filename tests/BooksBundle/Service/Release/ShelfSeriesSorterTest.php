<?php

namespace App\Tests\BooksBundle\Service\Release;

use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfSeries;
use App\BooksBundle\Model\RanobeDbSeries;
use App\BooksBundle\Model\SortedSeries;
use App\BooksBundle\Service\Release\NewVolumeFinder;
use App\BooksBundle\Service\Release\RanobeDbClient;
use App\BooksBundle\Service\Release\ShelfSeriesSorter;
use App\Tests\BooksBundle\ShelfSeriesTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * To which series of the shelf each book belongs, by its title and its path, and what each series and each sub-folder has of
 * its volumes.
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
        yield 'written with "&"' => ['Spice & Wolf Volume 1', '1.epub', 677, 1];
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

        $sorted = $this->sort([
            ['Saga, Vol. 5', 'a.epub'], ['Saga, Vol. 1', 'b.epub'], ['Saga, Vol. 1', 'c.epub'], ['Saga: Tales', 'd.epub'], ['Fanbook 1', 'e.epub'], ['Tale, Vol. 1', 'f.epub'],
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

    public function testTheSeriesThatAnAdminChoseForASubFolder(): void
    {
        self::addSeries($this->shelf, 1, 'Saga', ['Saga, Vol. 1' => 20200101]);
        self::addSeries($this->shelf, 2, 'Tale', ['Tale, Vol. 1' => 20200101, 'Tale, Vol. 2' => 20210101], null);
        $books = [['Saga, Vol. 1', 'Tale/1.epub'], ['Saga 2', 'Tale/Deeper/LN 02.epub'], ['Saga, Vol. 1', 'tale/3.epub'], ['Saga, Vol. 1', 'Tale.epub']];

        $this->assertSame([[1 => 0, 2 => 1], [3 => 0, 4 => 0]], [$this->volumes($books, 2), $this->volumes($books, 1)], 'Whatever the titles say. "tale" is another folder');

        $this->shelf->findPart('Tale')?->setRanobedbId(9);
        $this->assertSame([1 => 0, 2 => null, 3 => 0, 4 => 0], $this->volumes($books, 1), 'By their titles, as long as nobody read that series');
    }

    public function testTheNumberOfAVolumeIsNotTheOneOfASeries(): void
    {
        self::addSeries($this->shelf, 1, 'Saga', ['Saga, Vol. 1' => 20200101]);
        self::addSeries($this->shelf, 2, 'Saga 2', ['Saga 2, Vol. 1' => 20200101], 'sequel');
        self::addSeries($this->shelf, 3, 'Saga: Part 3', ['Saga: Part 3, Vol. 1' => 20200101], 'sequel');

        $this->assertSame([[1, 2], [3], [4]], array_column($this->sort([
            ['Saga - Volume 2', 'LN 02.epub'], ['Saga - Part 1 - Vol. 3', 'Vol 3.epub'], ['Saga 2 - Volume 1', '1.epub'], ['Saga - Part 3 - Volume 2', 'LN 02.epub'],
        ]), 'bookIds'));
    }

    /**
     * @return iterable<string, array{array<string, list<string>>, array<string, ?array{int, int, list<string>}>}> the volumes in
     *         each folder, and what each one has: owned, total, the new volumes
     */
    public static function folders(): iterable
    {
        yield 'only the parts of the folder' => [
            ['Part 1' => ['Part 1 Vol. 1', 'Part 1 Vol. 2'], 'Part 2' => ['Part 2 Vol. 1']],
            // The third part is of no folder
            ['Part 1' => [2, 2, []], 'Part 2' => [1, 2, ['Saga: Part 2 Vol. 2']]],
        ];
        yield 'two parts in a folder' => [
            ['Parts' => ['Part 1 Vol. 1', 'Part 2 Vol. 2']],
            ['Parts' => [2, 4, []]],
        ];
        yield 'new volumes only where the part goes on' => [
            ['Extra' => ['Part 1 Vol. 1', 'Part 2 Vol. 1', 'Part 3 Vol. 1'], 'Part 3' => ['Part 3 Vol. 2'], '' => []],
            ['Extra' => [3, 7, []], 'Part 3' => [1, 3, ['Saga: Part 3 Vol. 3']]],
        ];
        yield 'without a volume that is known' => [
            ['Tales' => ['Tales']],
            ['Tales' => [0, 7, []]],
        ];
        yield 'the last one is in the folder of the shelf' => [
            ['' => ['Part 1 Vol. 2'], 'Old' => ['Part 1 Vol. 1']],
            ['Old' => [1, 2, []]],
        ];
    }

    /**
     * @param array<string, list<string>>                      $folders
     * @param array<string, ?array{int, int, list<string>}> $expected
     */
    #[DataProvider('folders')]
    public function testHowMuchOfItsSeriesASubFolderHas(array $folders, array $expected): void
    {
        $volumes = ['Part 1 Vol. 1', 'Part 1 Vol. 2', 'Part 2 Vol. 1', 'Part 2 Vol. 2', 'Part 3 Vol. 1', 'Part 3 Vol. 2', 'Part 3 Vol. 3'];
        self::addSeries($this->shelf, 1, 'Saga', array_fill_keys(array_map(static fn (string $volume): string => "Saga: $volume", $volumes), 20200101) + ['Saga: Part 3 Vol. 4' => 20270101]);

        $this->assertSame($expected, $this->countFolders(array_map(static fn (array $titles): array => array_map(static fn (string $title): string => "Saga: $title", $titles), $folders)));
    }

    public function testASubFolderOfASeriesWithoutParts(): void
    {
        self::addSeries($this->shelf, 1, 'Saga', ['Saga, Vol. 1' => 20200101, 'Saga, Vol. 2' => 20200101, 'Saga: Tales' => 20200101, 'Saga, Vol. 3' => 20200101, 'Saga, Vol. 4' => 20200101]);

        $this->assertSame(['First' => [2, 5, []], 'Then' => [1, 5, ['Saga, Vol. 4']]], $this->countFolders(['First' => ['Saga, Vol. 1', 'Saga: Tales'], 'Then' => ['Saga, Vol. 3']]));
    }

    public function testTheSkippedVolumesOfASubFolderAreOfItsParts(): void
    {
        self::addSeries($this->shelf, 1, 'Saga', array_fill_keys(['Saga: Part 1 Vol. 1', 'Saga: Part 1 Vol. 2', 'Saga: Part 1 Vol. 3', 'Saga: Part 2 Vol. 1', 'Saga: Part 3 Vol. 1', 'Saga: Part 3 Vol. 2'], 20200101));
        $sorted = $this->sort([['Saga: Part 1 Vol. 1', 'One/1.epub'], ['Saga: Part 1 Vol. 3', 'One/3.epub'], ['Saga: Part 3 Vol. 2', 'Three/2.epub']]);
        $titles = fn (array $ids): array => array_column($this->sorter()->countFolder($sorted, $ids)['skipped_volumes'], 'title');

        $this->assertSame(['Saga: Part 1 Vol. 2', 'Saga: Part 2 Vol. 1', 'Saga: Part 3 Vol. 1'], array_column($sorted[0]->skippedVolumes, 'title'));
        $this->assertSame([['Saga: Part 1 Vol. 2'], ['Saga: Part 3 Vol. 1']], [$titles([1, 2]), $titles([3])], 'No folder has the second part');
    }

    /**
     * @param list<array{string, string}> $books
     */
    #[TestWith([[['Saga, Vol. 1-2', '1.epub'], ['Saga, Vol. 4', '4.epub']]])]
    #[TestWith([[['Saga Volumes 1 & 2 Collection', '1.epub'], ['Saga, Vol. 4', '4.epub']]])]
    #[TestWith([[['Saga, Vol. 1', 'Saga - LN 01-02.epub'], ['Saga, Vol. 4', '4.epub']]], 'only the file name says it')]
    public function testABookWithSeveralVolumesHidesTheSkippedOnes(array $books): void
    {
        self::addSeries($this->shelf, 1, 'Saga', array_fill_keys(['Saga, Vol. 1', 'Saga, Vol. 2', 'Saga, Vol. 3', 'Saga, Vol. 4', 'Saga, Vol. 5'], 20200101));

        [$series] = $this->sort($books);

        $this->assertSame([[], ['Saga, Vol. 5']], [$series->skippedVolumes, array_column($series->newVolumes, 'title')]);
    }

    /**
     * A series can have two volumes with one title. The books are the first of the two.
     */
    public function testAVolumeWithTheTitleOfAnotherOneThatIsThere(): void
    {
        self::addSeries($this->shelf, 1, 'Saga', array_fill_keys(['Saga, Vol. 1', 'Saga Vol. 1', 'Saga, Vol. 2', 'Saga Vol. 2', 'Saga, Vol. 3'], 20200101));

        [$series] = $this->sort([['Saga, Vol. 1', '1.epub'], ['Saga, Vol. 2', '2.epub']]);

        $this->assertSame([[], ['Saga, Vol. 3']], [$series->skippedVolumes, array_column($series->newVolumes, 'title')]);
    }

    public function testASubFolderWithSeveralSeriesHasNoCount(): void
    {
        self::addSeries($this->shelf, 1, 'Saga', ['Saga, Vol. 1' => 20200101]);
        self::addSeries($this->shelf, 2, 'Fanbook', ['Fanbook 1' => 20200101, 'Fanbook 2' => 20200101], 'side story');
        $folders = ['Others' => ['Saga, Vol. 1', 'Fanbook 1'], 'Fanbooks' => ['Fanbook 1', 'Unknown'], 'Unknown' => ['Unknown']];

        $this->assertSame(['Others' => null, 'Fanbooks' => [1, 2, ['Fanbook 2']], 'Unknown' => null], $this->countFolders($folders));

        $this->shelf->findOrNewPart('Others')->setRanobedbId(2);
        $this->assertSame([1, 2, ['Fanbook 2']], $this->countFolders($folders)['Others'], 'An admin chose one');
    }

    public function testShortStoriesDoNotTakeTheNumberOfTheVolumeAfterThem(): void
    {
        self::addSeries($this->shelf, 1, 'Saga', ['Saga: Volume 1' => 20200101, 'Saga: Short Stories' => 20200201, 'Saga: Volume 2' => 20200301]);

        $this->assertSame([1, 2, 3], $this->sort([['Saga Volume 1', '1.epub'], ['Saga: Short Stories', '2.epub'], ['Saga Volume 2', '3.epub']])[0]->bookIds);
        $this->assertSame(2, $this->sort([['Saga: Short Stories', '2.epub'], ['Saga Volume 2', '3.epub']])[0]->owned);
    }

    public function testShortStoriesAmongVolumesWithoutNumbers(): void
    {
        $titles = ['Saga of Rain' => 'main', 'Saga of Snow' => 'main', 'Saga: Tales' => 'sub', 'Saga of Wind' => 'main', 'Saga of Fire' => 'main'];
        $this->shelf->addSeries(1)->fill(new RanobeDbClient(new MockHttpClient(new JsonMockResponse(['series' => ['id' => 1, 'lang' => 'en', 'title' => 'Saga', 'books' => array_map(static fn (int $index, string $title, string $type): array => [
            'title' => $title, 'book_type' => $type, 'sort_order' => $index + 1, 'c_release_dates' => ['en' => 20200101],
        ], array_keys(array_keys($titles)), array_keys($titles), $titles)]])), new MockClock())->getSeries(1))->setRelation(ShelfSeries::MAIN);

        $row = $this->sort([['Saga of Rain, Vol. 1', '1.epub'], ['Saga of Snow, Vol. 2', '2.epub'], ['Saga of Wind, Vol. 3', '3.epub'], ['Saga of Fire, Vol. 4', '4.epub']])[0];

        $this->assertSame([4, 4, []], [$row->owned, $row->total, $row->newVolumes]);
    }

    public function testAVolumeWhoseTitleGoesOnAfterTheOneOfTheBook(): void
    {
        self::addSeries($this->shelf, 1, 'Saga', ['Saga, Vol. 1: The Sea' => 20200101, 'Saga, Vol. 2: The Land' => 20200201, 'Saga, Bonus Story, Vol. 1: The Sky' => 20200301, 'Saga, Bonus Story, Vol. 2: The Stars' => 20200401]);

        [$series] = $this->sort([['Saga, Vol. 1', '1.epub'], ['Saga, Vol. 2', '2.epub'], ['Saga! Bonus Story, Vol. 1', 'b1.epub'], ['Saga! Bonus Story, Vol. 2', 'b2.epub'], ['Saga', 'Extra.epub']]);

        $this->assertSame([4, 4, [1, 2, 3, 4, 5]], [$series->owned, $series->total, $series->bookIds], 'The bonus stories count from 1 again. "Saga" is the start of every title, so of none');
    }

    public function testTheSeriesWhoseMainTitleStartsLikeThatCountsMore(): void
    {
        $book = new Book()->setUrl('/Spice and Wolf/Landgatari/1.epub')->setBookMetadata(new BookMetadata()->setTitle('Landgatari'));

        // MangaBaka also gives a novel the titles of the ones after it
        $this->assertSame(2, ShelfSeriesSorter::findOfFolder($this->shelf, [$book], [1 => ['Seagatari: Sea Tale', 'Landgatari'], 2 => ['Landgatari: Land Tale', 'Landgatari']]));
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
     * @param array<string, list<string>> $folders the titles of the books of each folder, by its name
     *
     * @return array<string, ?array{int, int, list<string>}> how much of its series each sub-folder has
     */
    private function countFolders(array $folders): array
    {
        $books = $ids = [];
        foreach ($folders as $folder => $titles) {
            foreach ($titles as $title) {
                $books[] = [$title, ltrim("$folder/$title.epub", '/')];
                $ids[$folder][] = count($books);
            }
        }
        $sorted = $this->sort($books);
        unset($ids['']);

        return array_map(function (array $ids) use ($sorted): ?array {
            $count = $this->sorter()->countFolder($sorted, $ids);

            return $count === null ? null : [$count['owned'], $count['total'], array_column($count['new_volumes'], 'title')];
        }, $ids);
    }

    /**
     * @param list<array{?string, string}> $books as in sort()
     *
     * @return array<int, ?int> which volume of a series each of its books is, by the id of the book
     */
    private function volumes(array $books, int $series): array
    {
        $row = array_find($this->sort($books), static fn (SortedSeries $row): bool => $row->series->getRanobedbId() === $series);
        $volumes = $row->volumes + array_fill_keys($row->bookIds, null);
        ksort($volumes);

        return $volumes;
    }

    private function sorter(): ShelfSeriesSorter
    {
        return new ShelfSeriesSorter(new NewVolumeFinder(new MockClock('2026-12-31')));
    }

    /**
     * @param list<array{?string, string}> $books the title and the path below the shelf; the ids are 1, 2...
     *
     * @return list<SortedSeries>
     */
    private function sort(array $books): array
    {
        return $this->sorter()->sort($this->shelf, array_map(static fn (int $index, array $book): array => [
            'id' => $index + 1, 'title' => $book[0], 'url' => "/Spice and Wolf/$book[1]",
        ], array_keys($books), $books));
    }
}
