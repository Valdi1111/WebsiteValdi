<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\ProgressRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\MangaBundle\Service\Release\NewVolumeFinder;

/**
 * The series and the parts as the API answers them, with the progress of one user.
 */
class SeriesView
{
    public function __construct(
        private readonly SeriesRepository   $seriesRepository,
        private readonly PartRepository     $partRepository,
        private readonly ProgressRepository $progressRepository,
        private readonly CoverUrlGenerator  $coverUrlGenerator,
        private readonly ListEntryView      $listEntryView,
        private readonly NewVolumeFinder    $newVolumeFinder,
    ) {
    }

    /**
     * @param list<Series> $series
     *
     * @return list<array<string, mixed>>
     */
    public function summaries(User $user, array $series, string $filter = CoverUrlGenerator::FILTER_THUMB): array
    {
        $ids = array_map(static fn (Series $item): int => (int) $item->getId(), $series);
        $statistics = $this->seriesRepository->statistics($user, $ids);
        $first = $this->partRepository->findFirst($ids);
        $lastVolumes = $this->seriesRepository->lastVolumes($ids);

        return array_map(function (Series $item) use ($statistics, $first, $lastVolumes, $filter): array {
            $id = $item->getId();
            $counts = $statistics[$id] ?? null;
            $lastRead = $counts['lastRead'] ?? null;

            return [
                'id' => $id,
                'title' => $item->getTitle(),
                'path' => $item->getPath(),
                'reading_mode' => $item->getReadingMode(),
                'missing' => $item->isMissing(),
                'created' => $item->getCreated(),
                'updated' => $item->getUpdated(),
                'cover_url' => isset($first[$id]) ? $this->coverUrlGenerator->url($first[$id], $filter) : null,
                'parts_count' => (int) ($counts['parts'] ?? 0),
                'volumes_count' => (int) ($counts['volumes'] ?? 0),
                'chapters_count' => (int) ($counts['parts'] ?? 0) - (int) ($counts['volumes'] ?? 0),
                'finished_count' => (int) ($counts['finished'] ?? 0),
                'last_read' => $lastRead === null ? null : new \DateTimeImmutable($lastRead),
                'new_volumes_count' => count($this->newVolumeFinder->find($item->getReleases(), $lastVolumes[$id] ?? null)['new']),
            ];
        }, $series);
    }

    /**
     * One series: its summary, its parts in their order, the part to go on with, its entry in the list of the
     * trackers, and the volumes that came out.
     *
     * @return array<string, mixed>
     */
    public function detail(User $user, Series $series): array
    {
        $parts = $this->partRepository->findBySeries($series);
        $progress = $this->progressRepository->findByParts($user, $parts);

        return $this->summaries($user, [$series], CoverUrlGenerator::FILTER_COVER)[0] + [
            'continue' => $this->toContinue($parts, $progress),
            'list_entry' => $this->listEntryView->ofSeries($series),
            'releases' => $this->releases($series),
            'parts' => array_map(fn (Part $part): array => $this->part($part, $progress[$part->getId()] ?? null), $parts),
        ];
    }

    /**
     * What is known of the volumes in English: the last one, which tells how old the data are, and the ones that follow
     * the last volume of the library. Null for a series without numbered volumes, or never looked for.
     *
     * @return array<string, mixed>|null
     */
    private function releases(Series $series): ?array
    {
        $last = $this->seriesRepository->lastVolumes([(int) $series->getId()])[$series->getId()] ?? null;
        if ($last === null || $series->getReleasesChecked() === null) {
            return null;
        }
        $releases = $series->getReleases() ?? [];
        $volumes = $this->newVolumeFinder->find($releases, $last);

        return [
            'mangabaka_id' => $series->getMangabakaId(),
            'checked' => $series->getReleasesChecked(),
            'last_volume' => $releases === [] ? null : NewVolumeFinder::volume(array_last($releases)),
            'new_volumes' => $volumes['new'],
            'upcoming_volumes' => $volumes['upcoming'],
        ];
    }

    /**
     * The volumes to come of every series, by date.
     *
     * @return list<array{title: string, date: string, series: array{id: int, library_id: int, title: string}}>
     */
    public function upcomingVolumes(): array
    {
        $series = $this->seriesRepository->findInLibraries();
        $lastVolumes = $this->seriesRepository->lastVolumes(array_map(static fn (Series $item): int => (int) $item->getId(), $series));
        $upcoming = [];
        foreach ($series as $item) {
            foreach ($this->newVolumeFinder->find($item->getReleases(), $lastVolumes[$item->getId()] ?? null)['upcoming'] as $volume) {
                $upcoming[] = $volume + ['series' => ['id' => (int) $item->getId(), 'library_id' => (int) $item->getLibraryId(), 'title' => $item->getTitle()]];
            }
        }
        usort($upcoming, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        return $upcoming;
    }

    /**
     * The series of the list: their summaries, with the part to go on with for the ones the user has begun.
     *
     * @param list<Series> $series
     *
     * @return list<array<string, mixed>>
     */
    public function list(User $user, array $series): array
    {
        return array_map(function (Series $item, array $summary) use ($user): array {
            if ($summary['last_read'] === null) {
                return $summary + ['continue' => null];
            }
            $parts = $this->partRepository->findBySeries($item);

            return $summary + ['continue' => $this->toContinue($parts, $this->progressRepository->findByParts($user, $parts))];
        }, $series, $this->summaries($user, $series));
    }

    /**
     * @return array<string, mixed>
     */
    public function part(Part $part, ?Progress $progress): array
    {
        return [
            'id' => $part->getId(),
            'series_id' => $part->getSeries()->getId(),
            'path' => $part->getPath(),
            'name' => $part->getName(),
            'folder' => $part->getFolder(),
            'type' => $part->getType(),
            'kind' => $part->getKind(),
            'number' => $part->getNumber(),
            'label' => $part->getLabel(),
            'position' => $part->getPosition(),
            'fixed_position' => $part->getFixedPosition(),
            'page_count' => $part->getPageCount(),
            'size' => $part->getSize(),
            'error' => $part->getError(),
            'created' => $part->getCreated(),
            'cover_url' => $this->coverUrlGenerator->url($part, CoverUrlGenerator::FILTER_THUMB),
            'progress' => $progress === null ? null : [
                'page' => $progress->getPage(),
                'offset' => $progress->getPageOffset(),
                'finished' => $progress->isFinished(),
                'last_read' => $progress->getLastRead(),
            ],
        ];
    }

    /**
     * Where to go on reading: the part read last, or the next one to read when it is finished, then the ones before it
     * that are left. The first part when nothing was read, null when everything is.
     *
     * @param list<Part>           $parts    in their order
     * @param array<int, Progress> $progress by the id of the part
     *
     * @return array{part_id: int, label: string, page: int}|null
     */
    private function toContinue(array $parts, array $progress): ?array
    {
        $last = null;
        foreach ($progress as $row) {
            if ($last === null || $row->getLastRead() > $last->getLastRead()) {
                $last = $row;
            }
        }
        // "Mark as read" on many parts gives them the same time: the last of them counts
        $from = 0;
        foreach ($parts as $index => $part) {
            if ($last !== null && isset($progress[$part->getId()]) && $progress[$part->getId()]->getLastRead() == $last->getLastRead()) {
                $from = $index;
            }
        }
        foreach ([...array_slice($parts, $from), ...array_slice($parts, 0, $from)] as $part) {
            $row = $progress[$part->getId()] ?? null;
            if ($part->getError() === null && !$row?->isFinished()) {
                return ['part_id' => (int) $part->getId(), 'label' => $part->getLabel(), 'page' => $row?->getPage() ?? 1];
            }
        }

        return null;
    }
}
