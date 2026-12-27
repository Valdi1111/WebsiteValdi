<?php

namespace App\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Shelf;
use Symfony\Component\Clock\ClockInterface;

/**
 * The volumes of the series of a shelf that came out after the last one the shelf has.
 *
 * A volume is known by its part and its number: "Year 2 Vol. 4.5" comes after "Year 1 Vol. 11". Only what follows the
 * highest volume of the shelf is new, so a volume missing in the middle is not reported.
 */
class NewVolumeFinder
{
    private const string PART = '/\b(?:part|year|season)\s*(\d+)/i';
    /** "Vol. 3", "Volume 04.5", "LN 12" (file names) */
    private const string VOLUME = '/\b(?:vol(?:ume)?s?|v|ln)[\s._-]*(\d+(?:\.\d+)?)/i';

    public function __construct(private readonly ClockInterface $clock)
    {
    }

    /**
     * @param iterable<array{title: ?string, url: string}> $books the books of the shelf
     * @return list<array{title: string, date: string}> in order; `date` is "2026-12-26", "2026-12" or "2026"
     */
    public function find(Shelf $shelf, iterable $books): array
    {
        $releases = $shelf->getReleases() ?? [];
        if ($releases === []) {
            return [];
        }

        $last = null;
        $titles = [];
        foreach ($books as $book) {
            $title = (string) $book['title'];
            $titles[RanobeDbClient::normalize($title)] = true;
            $number = self::numberOf($title, $book['url']);
            if ($number !== null && ($last === null || $number > $last)) {
                $last = $number;
            }
        }
        if ($last === null) {
            // No volume to start from: an empty shelf, or titles without numbers
            return [];
        }

        $today = (int) $this->clock->now()->format('Ymd');
        $new = [];
        foreach (self::numbers($releases) as $index => $number) {
            $release = $releases[$index];
            if ($number > $last && $release['date'] <= $today && !isset($titles[RanobeDbClient::normalize($release['title'])])) {
                $new[] = ['title' => $release['title'], 'date' => self::date($release['date'])];
            }
        }

        return $new;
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
     * The number of each release. In a series that numbers its volumes one without a number (short stories) counts as
     * the volume before it; in a series that never does ("Rascal Does Not Dream of…") the position is the number.
     *
     * @param list<array{title: string, date: int}> $releases
     * @return list<array{int, float}>
     */
    private static function numbers(array $releases): array
    {
        $numbers = array_map(static fn (array $release): ?array => self::number($release['title']), $releases);
        $numbered = array_filter($numbers) !== [];
        $previous = [1, 0.0];
        foreach ($numbers as $index => $number) {
            $previous = $numbers[$index] = $number ?? ($numbered ? $previous : [1, (float) ($index + 1)]);
        }

        return $numbers;
    }

    /**
     * @return array{int, float}|null part (1 when the text names none) and volume, null without a volume. Two of them
     *                                compare in reading order
     */
    private static function number(string $text): ?array
    {
        if (!preg_match(self::VOLUME, $text, $volume, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        // Only before the volume: in "Vol. 5: The Men of the Kingdom Part 1" it belongs to the subtitle
        $before = substr($text, 0, $volume[0][1]);

        return [preg_match(self::PART, $before, $part) ? (int) $part[1] : 1, (float) $volume[1][0]];
    }

    private static function date(int $date): string
    {
        [$year, $month, $day] = sscanf((string) $date, '%4s%2s%2s');

        return implode('-', array_filter([$year, $month, $day], static fn (string $part): bool => $part !== '99'));
    }
}
