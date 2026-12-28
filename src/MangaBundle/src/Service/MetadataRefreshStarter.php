<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Command\MetadataRefreshCommand;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Queues a refresh of the metadata of a library, or adds to the one that is waiting or running.
 *
 * @phpstan-import-type Work from MetadataRefreshProgress
 */
class MetadataRefreshStarter
{
    public function __construct(
        private readonly MetadataRefreshProgress  $progress,
        private readonly SeriesMetadataRepository $seriesMetadataRepository,
        private readonly PartRepository           $partRepository,
        private readonly MessageBusInterface      $bus,
    ) {
    }

    /**
     * The whole library when neither series nor parts are given. What is not in the library is left out.
     *
     * @param ?list<int> $series
     * @param ?list<int> $parts
     */
    public function start(Library $library, ?array $series, ?array $parts, bool $replaceLocked): void
    {
        $work = [];
        foreach ($series === null && $parts !== null ? [] : $this->seriesMetadataRepository->findSeriesIds($library, $series) as $id) {
            $work[$id] = ['series' => $id, 'parts' => [], 'replace_locked' => $replaceLocked];
        }
        $partIds = [];
        foreach ($parts === null ? [] : $this->partRepository->findInLibrary($library, $parts) as $part) {
            $partIds[(int) $part->getSeries()->getId()][] = (int) $part->getId();
        }
        // Not with the whole series: only this one reads the files of the parts again
        foreach ($partIds as $id => $ids) {
            $work[] = ['series' => $id, 'parts' => $ids, 'replace_locked' => $replaceLocked];
        }
        $this->add($library, array_values($work));
    }

    /**
     * After a scan: matches the series that were never looked for on MangaBaka, and reads the ones it finds.
     */
    public function startNew(Library $library): void
    {
        $ids = $this->seriesMetadataRepository->findUntriedSeriesIds($library);
        if ($ids !== []) {
            $this->add($library, array_map(static fn (int $id): array => ['series' => $id, 'parts' => [], 'replace_locked' => false], $ids));
        }
    }

    /**
     * When what the library holds changes: also the series that were not found. If it stops half way, the next scan goes on
     * with the ones that are left.
     */
    public function startAgain(Library $library): void
    {
        $this->seriesMetadataRepository->forgetTries($library);
        $this->startNew($library);
    }

    /**
     * @param list<Work> $work
     */
    private function add(Library $library, array $work): void
    {
        $progress = $this->progress->of($library);
        $progress->change(function (?array $run) use ($progress, $library, $work): array {
            $active = in_array($run['status'] ?? null, ['queued', 'running'], true);
            if (!$active) {
                $run = $progress->queue();
                if ($work === []) {
                    return ['status' => 'completed'] + $run;
                }
                MetadataRefreshCommand::queue($this->bus, (int) $library->getId());
            }
            $new = array_values(array_filter($work, static fn (array $item): bool => !in_array($item, $run['work'], true)));

            return ['work' => [...$run['work'], ...$new], 'total' => $run['total'] + array_sum(array_map(self::count(...), $new))] + $run;
        });
    }

    /**
     * What an item is worth in `total` and `processed`: a series, or its parts.
     *
     * @param Work $item
     */
    public static function count(array $item): int
    {
        return max(1, count($item['parts']));
    }
}
