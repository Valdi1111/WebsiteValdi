<?php

namespace App\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfSeries;
use App\BooksBundle\Model\SortedSeries;

/**
 * Says to which series of its shelf each book belongs, and how much of each series is there.
 *
 * The titles decide: the folders are the ones of the user, and one of them can hold several series, or several of them the
 * parts of one.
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
     * @return list<SortedSeries> the series of the shelf in their order, without the hidden ones
     */
    public function sort(Shelf $shelf, array $books): array
    {
        $series = array_values(array_filter($shelf->getSeries(), static fn (ShelfSeries $row): bool => !$row->isHidden()));
        $titles = [];
        foreach ($series as $index => $row) {
            foreach ($row->getVolumes() as $volume => ['title' => $title]) {
                $titles[self::normalize($title)] ??= [$index, $volume];
            }
        }
        unset($titles['']);
        $names = array_map(self::names(...), $series);
        $numbers = array_map(self::numbers(...), $series);

        $found = [];
        $folder = $shelf->getPath() . '/';
        foreach ($series === [] ? [] : $books as $book) {
            $title = self::normalize((string) $book['title']);
            [$index, $volume] = $titles[$title] ?? [null, null];
            if ($index === null) {
                // Not the folder of the shelf: it often has the name of the main series
                $path = str_starts_with($book['url'], $folder) ? substr($book['url'], strlen($folder)) : $book['url'];
                $index = self::findByWords($title . ' ' . self::normalize($path), $names);
                $number = NewVolumeFinder::numberOf((string) $book['title'], $book['url']);
                $volume = $index === null || $number === null ? null : $numbers[$index][implode(' ', $number)] ?? null;
            }
            if ($index !== null) {
                $found[$index][] = ['volume' => $volume] + $book;
            }
        }

        return array_map(fn (int $index, ShelfSeries $row): SortedSeries => $this->series($row, $found[$index] ?? []), array_keys($series), $series);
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
        $owned = array_flip(array_filter(array_column($books, 'volume'), is_int(...)));
        $out = array_filter($series->getVolumes(), $this->newVolumeFinder->isOut(...));
        $volumes = $this->newVolumeFinder->find($series, $books);

        return new SortedSeries($series, array_column($books, 'id'), count($owned), count($owned + $out), $volumes['new'], $volumes['upcoming']);
    }

    /**
     * The words of each of its titles, without the ones that tell no series. Of the main series also what comes before the
     * subtitle, which a book often leaves out.
     *
     * @return list<array<string, int>> the words are the keys
     */
    private static function names(ShelfSeries $series): array
    {
        $titles = $series->getTitles();
        if ($series->isMain()) {
            array_push($titles, ...array_map(RanobeDbClient::withoutSubtitle(...), $titles));
        }
        $names = array_map(static fn (string $title): array => explode(' ', self::normalize($title)), $titles);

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
     * "Saga".
     *
     * @param list<list<array<string, int>>> $names of each series, as names()
     */
    private static function findByWords(string $text, array $names): ?int
    {
        $words = array_flip(explode(' ', $text));
        $found = null;
        $most = 0;
        foreach ($names as $index => $titles) {
            foreach ($titles as $title) {
                if (count($title) > $most && array_diff_key($title, $words) === []) {
                    $found = $index;
                    $most = count($title);
                }
            }
        }

        return $found;
    }

    private static function normalize(string $title): string
    {
        return RanobeDbClient::normalize((string) preg_replace('/\((?:light novel|premium)\)/i', ' ', $title));
    }
}
