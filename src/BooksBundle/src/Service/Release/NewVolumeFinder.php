<?php

namespace App\BooksBundle\Service\Release;

use App\BooksBundle\Entity\ShelfSeries;
use App\BooksBundle\Model\RanobeDbSeries;
use Symfony\Component\Clock\ClockInterface;

/**
 * The volumes of a series that a shelf does not have, in the order of the series on RanobeDB: after its last one the ones
 * that are out in English and the ones with a date to come, and before it the ones that were skipped. That order knows where
 * a "Vol. 99.9" and the short stories are, and their numbers do not.
 *
 * @phpstan-import-type Volume from RanobeDbSeries
 */
class NewVolumeFinder
{
    private const string PART = '/\b(?:part|year|season)\s*(\d+)/i';
    /** "Vol. 3", "Volume 04.5", "LN 12" (file names) */
    private const string VOLUME = '/\b(?:vol(?:ume)?s?|v|ln)[\s._-]*(\d+(?:\.\d+)?)/i';
    /** The last volume of a book with several: "Vol. 1-3", "Volumes 1 & 2" */
    private const string UP_TO = '/\b(?:vol(?:ume)?s?|v|ln)[\s._-]*(\d+)\s*[-–~+&]\s*(?:vol(?:ume)?s?[\s._-]*|v|ln[\s._-]*)?(\d+)/i';

    public function __construct(private readonly ClockInterface $clock)
    {
    }

    /**
     * @param list<array{title: ?string, url: string, volume: ?int}> $books the ones of that series; `volume` is the index in
     *                                                                      ShelfSeries::getVolumes(), null for none of them
     *
     * @return array{new: list<array{title: string, date: string}>, skipped: list<array{title: string, date: string}>, upcoming: list<array{title: string, date: string}>}
     *               `new` and `skipped` in the order of the series, `upcoming` by date; `date` is "2026-12-26", "2026-12",
     *               "2026", or "" when not even the year is known
     */
    public function find(ShelfSeries $series, array $books): array
    {
        $volumes = $series->getVolumes();
        $owned = array_filter(array_column($books, 'volume'), is_int(...));

        // A series can have two volumes with one title, and the book is the first of them
        $titles = array_flip(array_map(static fn (int $index): string => RanobeDbClient::normalize($volumes[$index]['title']), $owned));
        $isOther = static fn (array $volume): bool => !isset($titles[RanobeDbClient::normalize($volume['title'])]);

        $skipped = array_values(array_filter($this->skipped($volumes, $books), $isOther));
        $found = ['new' => [], 'skipped' => array_map(self::toArray(...), $skipped), 'upcoming' => []];
        foreach ($owned === [] ? self::afterNumber($volumes, $books) : array_slice($volumes, max($owned) + 1) as $volume) {
            if ($volume['date'] !== null && $isOther($volume)) {
                $found[$this->isOut($volume) ? 'new' : 'upcoming'][] = self::toArray($volume);
            }
        }
        usort($found['upcoming'], self::compareDates(...));

        return $found;
    }

    /**
     * Whether a volume came out in English.
     *
     * @param Volume $volume
     */
    public function isOut(array $volume): bool
    {
        return $volume['date'] !== null && $volume['date'] <= (int) $this->clock->now()->format('Ymd');
    }

    /**
     * The first to come out first. A month without its day, or a year without its month, goes after the dates in it.
     *
     * @param array{date: string} $a
     * @param array{date: string} $b
     */
    public static function compareDates(array $a, array $b): int
    {
        return str_pad($a['date'] ?: '9999', 10, '-99') <=> str_pad($b['date'] ?: '9999', 10, '-99');
    }

    /**
     * The number of a book. The title first: it names the part too, while file names count in many ways.
     *
     * @return array{int, float}|null as number()
     */
    public static function numberOf(string $title, string $url): ?array
    {
        return self::number($title) ?? self::number(pathinfo($url, PATHINFO_FILENAME));
    }

    /**
     * The path of a book up to the volume number of its file name: "/Saga/Saga - " for "/Saga/Saga - LN 03.epub"
     *
     * @return ?string null when the file name has no number
     */
    public static function pathBeforeNumber(string $url): ?string
    {
        $parts = preg_split(self::VOLUME, pathinfo($url, PATHINFO_FILENAME), 2);

        return count($parts) === 2 ? dirname($url) . '/' . $parts[0] : null;
    }

    /**
     * The volumes that are out, between the first and the last one of the books. None when it is not sure which volume each
     * book is: one that is none of them, that has the same volume as another one, or that holds several volumes can be the
     * volume that seems to be skipped.
     *
     * @param list<Volume>                                           $volumes
     * @param list<array{title: ?string, url: string, volume: ?int}> $books
     *
     * @return list<Volume>
     */
    private function skipped(array $volumes, array $books): array
    {
        $owned = array_column($books, 'volume');
        if ($owned === [] || in_array(null, $owned, true) || count(array_unique($owned)) < count($owned)
            || array_any($books, static fn (array $book): bool => self::holdsSeveral((string) $book['title']) || self::holdsSeveral(pathinfo($book['url'], PATHINFO_FILENAME)))) {
            return [];
        }
        $between = array_slice($volumes, min($owned), max($owned) - min($owned), true);

        return array_values(array_filter(array_diff_key($between, array_flip($owned)), $this->isOut(...)));
    }

    private static function holdsSeveral(string $name): bool
    {
        return preg_match(self::UP_TO, $name, $match) === 1 && (int) $match[2] > (int) $match[1];
    }

    /**
     * For books that are none of the volumes, and so have no place in the series: the releases with a higher number than
     * every book. None when no book has a number.
     *
     * @param list<Volume>                             $volumes
     * @param list<array{title: ?string, url: string}> $books
     *
     * @return list<Volume>
     */
    private static function afterNumber(array $volumes, array $books): array
    {
        $owned = array_filter(array_map(static fn (array $book): ?array => self::numberOf((string) $book['title'], $book['url']), $books));
        if ($owned === []) {
            return [];
        }
        $releases = array_values(array_filter($volumes, static fn (array $volume): bool => $volume['date'] !== null));
        $after = array_filter(self::numbers($releases), static fn (array $number): bool => $number > max($owned));

        return array_values(array_intersect_key($releases, $after));
    }

    /**
     * The number of each release. In a series that numbers its volumes one without a number (short stories) counts as
     * the volume before it; in a series that never does ("Rascal Does Not Dream of…") its place is the number.
     *
     * @param list<Volume> $releases
     * @return list<array{int, float}>
     */
    private static function numbers(array $releases): array
    {
        $numbers = array_map(static fn (array $release): ?array => self::number($release['title']), $releases);
        $numbered = array_filter($numbers) !== [];
        $previous = [1, 0.0];
        foreach ($numbers as $index => $number) {
            $previous = $numbers[$index] = $number ?? ($numbered ? $previous : [1, (float) $releases[$index]['place']]);
        }

        return $numbers;
    }

    /**
     * @return array{int, float}|null part (1 when the text names none) and volume, null without a volume. Two of them
     *                                compare in reading order
     */
    public static function number(string $text): ?array
    {
        if (!preg_match(self::VOLUME, $text, $volume, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        // Only before the volume: in "Vol. 5: The Men of the Kingdom Part 1" it belongs to the subtitle
        $before = substr($text, 0, $volume[0][1]);

        return [preg_match(self::PART, $before, $part) ? (int) $part[1] : 1, (float) $volume[1][0]];
    }

    /**
     * The part of each volume of a series: the one of the volume before it when its title has no number.
     *
     * @param list<Volume> $volumes
     *
     * @return list<int>
     */
    public static function parts(array $volumes): array
    {
        $part = 1;

        return array_map(static function (array $volume) use (&$part): int {
            return $part = (self::number($volume['title']) ?? self::number($volume['latin'] ?? ''))[0] ?? $part;
        }, $volumes);
    }

    /**
     * @param Volume $volume
     *
     * @return array{title: string, date: string}
     */
    private static function toArray(array $volume): array
    {
        return ['title' => $volume['title'], 'date' => self::date($volume['date'])];
    }

    private static function date(int $date): string
    {
        [$year, $month, $day] = sscanf((string) $date, '%4s%2s%2s');

        return implode('-', array_filter([$year, $month, $day], static fn (string $part): bool => $part !== '99' && $part !== '9999'));
    }
}
