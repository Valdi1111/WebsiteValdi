<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\PartOrder;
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
        private readonly MetadataView       $metadataView,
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
        $metadata = $this->metadataView->series($series, $first, $filter);

        return array_map(function (Series $item) use ($statistics, $lastVolumes, $metadata): array {
            $id = $item->getId();
            $counts = $statistics[$id] ?? null;
            $lastRead = $counts['lastRead'] ?? null;

            return [
                'id' => $id,
                'title' => $item->getTitle(),
                'path' => $item->getPath(),
                'reading_mode' => $item->getReadingMode(),
                'reading_direction' => $item->getReadingDirection(),
                'state' => $item->getState(),
                // Of a series that is gone, every part is
                'missing_count' => $item->isPresent() ? (int) ($counts['missing'] ?? 0) : 0,
                'created' => $item->getCreated(),
                'updated' => $item->getUpdated(),
                'parts_count' => (int) ($counts['parts'] ?? 0),
                'volumes_count' => (int) ($counts['volumes'] ?? 0),
                'chapters_count' => (int) ($counts['parts'] ?? 0) - (int) ($counts['volumes'] ?? 0),
                'finished_count' => (int) ($counts['finished'] ?? 0),
                'last_read' => $lastRead === null ? null : new \DateTimeImmutable($lastRead),
                'new_volumes_count' => count($this->newVolumeFinder->find($item->getReleases(), $lastVolumes[$id] ?? null)['new']),
            ] + $metadata[$id];
        }, $series);
    }

    /**
     * One series: its summary, its parts in their order, the part to go on with, and the volumes that came out.
     *
     * @return array<string, mixed>
     */
    public function detail(User $user, Series $series): array
    {
        $parts = $this->partRepository->findBySeries($series);
        $progress = $this->progressRepository->findByParts($user, $parts);
        $metadata = $this->metadataView->parts($parts);

        return $this->summaries($user, [$series], CoverUrlGenerator::FILTER_COVER)[0] + $this->metadataView->detail($series) + [
            'library_reading_mode' => $series->getLibrary()->getReadingMode(),
            'library_reading_direction' => $series->getLibrary()->getReadingDirection(),
            'plain_number' => $series->getPlainNumber(),
            'library_plain_number' => $series->getLibrary()->getPlainNumber(),
            'original_url' => $series->getOriginalUrl(),
            'translation_group' => $series->getTranslationGroup(),
            'continue' => $this->toContinue($parts, $progress),
            'releases' => $this->releases($series),
            'parts' => array_map(fn (Part $part): array => $this->part($part, $progress[$part->getId()] ?? null, $metadata[$part->getId()]), PartOrder::withMissingInPlace($parts)),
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
            $progress = $this->progressRepository->findByParts($user, $parts);
            // The user may have read only parts that are gone
            $begun = array_any($parts, static fn (Part $part): bool => $part->isPresent() && isset($progress[$part->getId()]));

            return $summary + ['continue' => $begun ? $this->toContinue($parts, $progress) : null];
        }, $series, $this->summaries($user, $series));
    }

    /**
     * @param array<string, mixed>|null $metadata of the part, from MetadataView::parts(); null reads them
     *
     * @return array<string, mixed>
     */
    public function part(Part $part, ?Progress $progress, ?array $metadata = null): array
    {
        return [
            'id' => $part->getId(),
            'series_id' => $part->getSeries()->getId(),
            'path' => $part->getPath(),
            'name' => $part->getName(),
            'folder' => $part->getFolder(),
            'type' => $part->getType(),
            'state' => $part->getState(),
            'counted' => $part->isCounted(),
            'kind' => $part->getKind(),
            'number' => $part->getNumber(),
            'label' => $part->getLabel(),
            'position' => $part->getPosition(),
            'fixed_position' => $part->getFixedPosition(),
            'page_count' => $part->getPageCount(),
            'size' => $part->getSize(),
            'error' => $part->getError(),
            'convertible' => $part->isConvertible(),
            'created' => $part->getCreated(),
            'progress' => $progress === null ? null : [
                'page' => $progress->getPage(),
                'offset' => $progress->getPageOffset(),
                'finished' => $progress->isFinished(),
                'last_read' => $progress->getLastRead(),
            ],
        ] + ($metadata ?? $this->metadataView->parts([$part])[$part->getId()]);
    }

    /**
     * Where to go on reading: the part read last, or the next one to read when it is finished, then the ones before it
     * that are left. The first part when nothing was read, null when everything that counts is. The missing parts are left
     * out.
     *
     * @param list<Part>           $parts    in their order
     * @param array<int, Progress> $progress by the id of the part
     *
     * @return array{part_id: int, label: string, page: int}|null
     */
    private function toContinue(array $parts, array $progress): ?array
    {
        $parts = array_values(array_filter($parts, static fn (Part $part): bool => $part->isPresent()));
        $progress = array_intersect_key($progress, array_flip(array_map(static fn (Part $part): int => (int) $part->getId(), $parts)));
        $isLeft = static fn (Part $part): bool => $part->getError() === null && !($progress[$part->getId()] ?? null)?->isFinished();
        if (!array_any($parts, static fn (Part $part): bool => $part->isCounted() && $isLeft($part))) {
            return null;
        }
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
        $next = array_find([...array_slice($parts, $from), ...array_slice($parts, 0, $from)], $isLeft);

        return ['part_id' => (int) $next->getId(), 'label' => $next->getLabel(), 'page' => ($progress[$next->getId()] ?? null)?->getPage() ?? 1];
    }
}
