<?php

namespace App\MangaBundle\Service\Release;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\PartName;
use App\MangaBundle\Model\PartType;
use Symfony\Component\Clock\ClockInterface;

/**
 * The volumes that a series does not have, by their numbers: after its last one the ones that are out in English and the ones
 * with a date to come, and before it the ones that were skipped.
 *
 * @phpstan-type Volume array{title: string, date: ?string} `date`: null when only the numbers of the files tell the volume
 * @phpstan-type OwnVolume array{number: ?float, state: DiskState, path: string, type: PartType} SeriesRepository::volumes()
 */
class NewVolumeFinder
{
    /** From here on a number is a year or a date */
    private const int MAX_NUMBER = 1000;

    public function __construct(private readonly ClockInterface $clock)
    {
    }

    /**
     * @param list<OwnVolume> $volumes     the ones of the series, in every state
     * @param bool            $hasChapters whether the series has chapters too
     *
     * @return array{new: list<Volume>, skipped: list<Volume>, upcoming: list<Volume>} `new` and `skipped` by number,
     *                                                                                 `upcoming` by date
     */
    public function find(Series $series, array $volumes, bool $hasChapters = false): array
    {
        $found = ['new' => [], 'skipped' => [], 'upcoming' => []];
        $last = self::last($volumes);
        if ($last === null) {
            // Nothing to start from
            return $found;
        }
        $today = $this->clock->now()->format('Y-m-d');
        foreach ($series->getReleases() ?? [] as $release) {
            if ($release['number'] > $last) {
                $found[$release['date'] <= $today ? 'new' : 'upcoming'][] = self::volume($release);
            }
        }
        usort($found['upcoming'], static fn (array $a, array $b): int => $a['date'] <=> $b['date']);
        if (!$hasChapters) {
            $found['skipped'] = self::skipped($series, $volumes, $last, $today);
        }

        return $found;
    }

    /**
     * The highest number of the volumes that are on the disk.
     *
     * @param list<OwnVolume> $volumes
     *
     * @return ?float null when none of them has a number
     */
    public static function last(array $volumes): ?float
    {
        $present = array_filter($volumes, static fn (array $volume): bool => $volume['state'] === DiskState::Present && $volume['number'] !== null);

        return $present === [] ? null : max(array_column($present, 'number'));
    }

    /**
     * @param array{number: float, date: ?string} $release
     *
     * @return Volume
     */
    public static function volume(array $release): array
    {
        return ['title' => 'Volume ' . $release['number'], 'date' => $release['date']];
    }

    /**
     * The volumes that came out, between the first and the last one of the series. One whose file is gone, or that is
     * ignored, was not skipped. None when it is not sure which volumes the files are.
     *
     * @param list<OwnVolume> $volumes
     *
     * @return list<Volume>
     */
    private static function skipped(Series $series, array $volumes, float $last, string $today): array
    {
        $numbers = array_column($volumes, 'number');
        if (in_array(null, $numbers, true) || $last >= self::MAX_NUMBER
            || array_any($volumes, static fn (array $volume): bool => PartName::of(new Part($series, $volume['path'], $volume['type']))->several)) {
            return [];
        }
        $first = min($numbers);
        // Without releases every whole number is a volume that came out
        $releases = $series->getReleases() ?: array_map(static fn (int $number): array => ['number' => (float) $number, 'date' => null], range((int) $first, (int) $last));
        $skipped = array_filter($releases, static fn (array $release): bool => $release['number'] > $first && $release['number'] < $last
            && $release['date'] <= $today && !in_array($release['number'], $numbers, true));

        return array_map(self::volume(...), array_values($skipped));
    }
}
