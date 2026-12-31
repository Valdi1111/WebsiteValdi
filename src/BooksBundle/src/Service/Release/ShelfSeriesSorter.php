<?php

namespace App\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfSeries;
use App\BooksBundle\Model\SortedSeries;
use App\BooksBundle\Service\BookFolderGrouper;

/**
 * Says to which series of its shelf each book belongs, and how much of each series is there.
 *
 * The titles decide, unless an admin chose the series of a sub-folder: the folders are the ones of the user, and one of them
 * can hold several series, or several of them the parts of one.
 */
class ShelfSeriesSorter
{
    /** A title with only these words tells no series */
    private const array COMMON_WORDS = ['the', 'a', 'an', 'of', 'no', 'to', 'and', 'vol', 'volume', 'light', 'novel', 'ln', 'premium'];

    public function __construct(private readonly NewVolumeFinder $newVolumeFinder)
    {
    }

    /**
     * A book that is in none of them is in no list.
     *
     * @param list<array{id: int, title: ?string, url: string}> $books the ones of the shelf by path
     *
     * @return list<SortedSeries> the series of the shelf in their order
     */
    public function sort(Shelf $shelf, array $books): array
    {
        $series = $shelf->getSeries();
        $path = (string) $shelf->getPath();
        $titles = array_map(self::titles(...), $series);
        $names = array_map(self::names(...), $series);
        $numbers = array_map(self::numbers(...), $series);
        $chosen = self::chosen($shelf, $series);

        $found = [];
        foreach ($series === [] ? [] : $books as $book) {
            $title = self::normalize((string) $book['title']);
            $index = $chosen[BookFolderGrouper::folderOf($book['url'], $path) ?? '']
                ?? array_find_key($titles, static fn (array $volumes): bool => isset($volumes[$title]))
                ?? self::findByWords(self::textOf($title, $book['url'], $path), $names);
            if ($index !== null) {
                $number = NewVolumeFinder::numberOf((string) $book['title'], $book['url']);
                $volume = $titles[$index][$title]
                    ?? self::findByStart($title, $titles[$index])
                    ?? ($number === null ? null : $numbers[$index][implode(' ', $number)] ?? null);
                $found[$index][] = ['volume' => $volume] + $book;
            }
        }

        return array_map(fn (int $index, ShelfSeries $row): SortedSeries => $this->series($row, $found[$index] ?? []), array_keys($series), $series);
    }

    /**
     * As sort().
     *
     * @param list<Book> $books the ones of the shelf by path, with their metadata
     *
     * @return list<SortedSeries>
     */
    public function sortBooks(Shelf $shelf, array $books): array
    {
        return $this->sort($shelf, array_map(static fn (Book $book): array => [
            'id' => (int) $book->getId(),
            'title' => $book->getBookMetadata()?->getTitle(),
            'url' => (string) $book->getUrl(),
        ], $books));
    }

    /**
     * How much of its series a sub-folder has. Only the parts that its books are of count: the folder "Part 2" of a series
     * with five parts has 4 volumes of 4, not of 33.
     *
     * @param list<SortedSeries> $series  the ones of the whole shelf
     * @param list<int>          $bookIds the ones of the folder
     *
     * @return ?array{series: ShelfSeries, owned: int, total: int, new_volumes: list<array{title: string, date: string}>, skipped_volumes: list<array{title: string, date: string}>}
     *         null when its books belong to none, or to more than one
     */
    public function countFolder(array $series, array $bookIds): ?array
    {
        $own = array_values(array_filter($series, static fn (SortedSeries $row): bool => array_intersect($row->bookIds, $bookIds) !== []));
        if (count($own) !== 1) {
            return null;
        }
        [$row] = $own;
        $volumes = $row->series->getVolumes();
        $parts = NewVolumeFinder::parts($volumes);
        $owned = array_intersect_key($parts, array_flip(array_intersect_key($row->volumes, array_flip($bookIds))));
        $out = array_filter(array_intersect($parts, $owned ?: $parts), fn (int $index): bool => $this->newVolumeFinder->isOut($volumes[$index]), ARRAY_FILTER_USE_KEY);

        // Each new volume is in one folder: the one with the last volume of its part
        $last = array_key_last($owned);
        $isLast = $last !== null && $last === array_key_last(array_intersect(array_intersect_key($parts, array_flip($row->volumes)), [$parts[$last]]));
        $partOf = array_combine(array_column($volumes, 'title'), $parts);
        $ofParts = static fn (array $found, array $parts): array => array_values(array_filter($found, static fn (array $volume): bool => in_array($partOf[$volume['title']], $parts, true)));

        return [
            'series' => $row->series,
            'owned' => count($owned),
            'total' => count($owned + $out),
            'new_volumes' => $isLast ? $ofParts($row->newVolumes, [$parts[$last]]) : [],
            'skipped_volumes' => $ofParts($row->skippedVolumes, $owned),
        ];
    }

    /**
     * The series that the books of a folder belong to, by the words of its titles as in sort().
     *
     * @param list<Book>               $books  of a sub-folder of the shelf
     * @param array<int, list<string>> $titles every title of each series, by its id
     *
     * @return ?int its id, null when they belong to none, or to more than one
     */
    public static function findOfFolder(Shelf $shelf, array $books, array $titles): ?int
    {
        $names = array_map(self::wordsOf(...), $titles);
        $found = [];
        foreach ($books as $book) {
            $text = self::textOf(self::normalize((string) $book->getBookMetadata()?->getTitle()), (string) $book->getUrl(), (string) $shelf->getPath());
            $found[self::findByWords($text, $names) ?? 0] = true;
        }
        unset($found[0]);

        return count($found) === 1 ? array_key_first($found) : null;
    }

    /**
     * The books where the main series starts in a shelf: its first volume that is there, once for each edition.
     *
     * @param list<SortedSeries> $series
     *
     * @return list<int> their ids
     */
    public static function findStart(array $series): array
    {
        $volumes = array_find($series, static fn (SortedSeries $row): bool => $row->series->isMain())->volumes ?? [];

        return array_keys($volumes, array_first($volumes), true);
    }

    /**
     * The book that gives a shelf its cover when no admin chose one: the lowest volume of the main series that has a cover,
     * else the first book.
     *
     * @param list<SortedSeries> $series
     * @param array<int, ?bool>  $covers whether each book of the shelf has a cover, by its id, in the order of the paths
     */
    public static function findCoverBook(array $series, array $covers): ?int
    {
        $covers = array_filter($covers);
        $main = array_find($series, static fn (SortedSeries $row): bool => $row->series->isMain());

        return array_find($main->bookIds ?? [], static fn (int $id): bool => isset($covers[$id])) ?? array_key_first($covers);
    }

    /**
     * @param list<array{id: int, title: ?string, url: string, volume: ?int}> $books
     */
    private function series(ShelfSeries $series, array $books): SortedSeries
    {
        // Stable: two editions of a volume stay by path
        usort($books, static fn (array $a, array $b): int => ($a['volume'] ?? PHP_INT_MAX) <=> ($b['volume'] ?? PHP_INT_MAX));
        $ownVolumes = array_filter(array_column($books, 'volume', 'id'), is_int(...));
        $owned = array_flip($ownVolumes);
        $out = array_filter($series->getVolumes(), $this->newVolumeFinder->isOut(...));
        $volumes = $this->newVolumeFinder->find($series, $books);

        return new SortedSeries($series, array_column($books, 'id'), $ownVolumes, count($owned), count($owned + $out), $volumes['new'], $volumes['skipped'], $volumes['upcoming']);
    }

    /**
     * The series that an admin chose for the sub-folders.
     *
     * @param list<ShelfSeries> $series
     *
     * @return array<string, int> the index of the series by the name of the folder
     */
    private static function chosen(Shelf $shelf, array $series): array
    {
        $chosen = [];
        foreach ($shelf->getParts() as $part) {
            $index = array_find_key($series, static fn (ShelfSeries $row): bool => $row->getRanobedbId() === $part->getRanobedbId());
            if ($index !== null) {
                $chosen[$part->getFolder()] = $index;
            }
        }

        return $chosen;
    }

    /**
     * The volumes by their title.
     *
     * @return array<string, int> the index of the volume
     */
    private static function titles(ShelfSeries $series): array
    {
        $titles = [];
        foreach ($series->getVolumes() as $index => ['title' => $title]) {
            $titles[self::normalize($title)] ??= $index;
        }
        unset($titles['']);

        return $titles;
    }

    /**
     * Where the titles of the series are looked for: the title of the book, and its path below the folder of the shelf, which
     * often has the name of the main series.
     */
    private static function textOf(string $title, string $url, string $path): string
    {
        return $title . ' ' . self::normalize(str_starts_with($url, "$path/") ? substr($url, strlen($path)) : $url);
    }

    /**
     * The words of each of its titles. Of the main series also what comes before the subtitle, which a book often leaves out.
     *
     * @return list<array<string, int>> as wordsOf()
     */
    private static function names(ShelfSeries $series): array
    {
        $titles = $series->getTitles();
        if ($series->isMain()) {
            array_push($titles, ...array_map(RanobeDbClient::withoutSubtitle(...), $titles));
        }

        return self::wordsOf($titles);
    }

    /**
     * The words of each title, without the titles that tell no series. An "and" can be an "&" in the book, which is no word.
     *
     * @param list<string> $titles
     *
     * @return list<array<string, int>> the words are the keys
     */
    private static function wordsOf(array $titles): array
    {
        $names = array_map(static fn (string $title): array => array_diff(self::words(self::normalize($title)), ['and']), $titles);

        return array_map(array_flip(...), array_values(array_filter($names, static fn (array $words): bool => array_diff($words, self::COMMON_WORDS, ['']) !== [])));
    }

    /**
     * The volumes by their part and number. Where a title has no number it is the place in the series, as for a volume that
     * is only in Japanese, unless another volume has that number in its title.
     *
     * @return array<string, int> the index of the volume by "part number"
     */
    private static function numbers(ShelfSeries $series): array
    {
        $numbers = $places = [];
        foreach ($series->getVolumes() as $index => $volume) {
            $number = NewVolumeFinder::number($volume['title']) ?? NewVolumeFinder::number($volume['latin'] ?? '');
            if ($number !== null) {
                $numbers[implode(' ', $number)] ??= $index;
            } else {
                $places['1 ' . $volume['place']] = $index;
            }
        }

        return $numbers + $places;
    }

    /**
     * The series with a title whose words are all there. The title with the most words wins: "Saga Side Story" before
     * "Saga". Then the one whose main title starts with these words, because a series can have the title of another one
     * among its other titles.
     *
     * @param array<int, list<array<string, int>>> $names of each series, as wordsOf()
     *
     * @return ?int its key in $names
     */
    private static function findByWords(string $text, array $names): ?int
    {
        $words = array_flip(self::words($text));
        $found = null;
        $best = [0, false];
        foreach ($names as $index => $titles) {
            foreach ($titles as $title) {
                $rank = [count($title), array_slice($titles[0], 0, count($title), true) === $title];
                if ($rank > $best && array_diff_key($title, $words) === []) {
                    $found = $index;
                    $best = $rank;
                }
            }
        }

        return $found;
    }

    /**
     * A number is one word with what it counts, "part2": otherwise the second volume of "Saga: Part 1" would have all the
     * words of "Saga: Part 2".
     *
     * @param string $text as normalize() gives it
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        return explode(' ', (string) preg_replace('/(?<![^ ])(part|year|season|volume|vol|v|ln) (?=\d)/', '$1', $text));
    }

    /**
     * The only volume whose title goes on after the one of the book: "Saga, Bonus Story, Vol. 1: The Sky" for "Saga! Bonus
     * Story, Vol. 1". Its number alone would be the one of another volume.
     *
     * @param array<string, int> $titles as titles()
     */
    private static function findByStart(string $title, array $titles): ?int
    {
        $found = $title === '' ? [] : array_filter($titles, static fn (string $other): bool => str_starts_with($other, $title . ' '), ARRAY_FILTER_USE_KEY);

        return count($found) === 1 ? current($found) : null;
    }

    private static function normalize(string $title): string
    {
        return RanobeDbClient::normalize((string) preg_replace('/\((?:light novel|premium)\)/i', ' ', $title));
    }
}
