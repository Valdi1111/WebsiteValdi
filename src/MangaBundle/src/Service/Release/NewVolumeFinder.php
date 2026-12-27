<?php

namespace App\MangaBundle\Service\Release;

use Symfony\Component\Clock\ClockInterface;

/**
 * The volumes that follow the last one of a series: the ones that are out in English, and the ones with a date to come.
 * As for the shelves of the books, a volume missing in the middle is not reported.
 *
 * @phpstan-type Volume array{title: string, date: string}
 */
class NewVolumeFinder
{
    public function __construct(private readonly ClockInterface $clock)
    {
    }

    /**
     * @param list<array{number: float, date: string}>|null $releases Series::getReleases()
     * @param ?float                                        $last     the highest number of its volumes, null without one
     *
     * @return array{new: list<Volume>, upcoming: list<Volume>} `new` by number, `upcoming` by date
     */
    public function find(?array $releases, ?float $last): array
    {
        $found = ['new' => [], 'upcoming' => []];
        if ($last === null) {
            // Nothing to start from
            return $found;
        }
        $today = $this->clock->now()->format('Y-m-d');
        foreach ($releases ?? [] as $release) {
            if ($release['number'] > $last) {
                $found[$release['date'] <= $today ? 'new' : 'upcoming'][] = self::volume($release);
            }
        }
        usort($found['upcoming'], static fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        return $found;
    }

    /**
     * @param array{number: float, date: string} $release
     *
     * @return Volume
     */
    public static function volume(array $release): array
    {
        return ['title' => 'Volume ' . $release['number'], 'date' => $release['date']];
    }
}
