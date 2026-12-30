<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Repository\LibraryRepository;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\ProgressRepository;
use App\MangaBundle\Repository\SeriesRepository;

/**
 * The rows of the home page: what the user goes on reading, then what was added to each library. One item for each
 * series. The number of queries depends on the number of libraries only.
 */
class Dashboard
{
    private const int LIMIT = 20;

    public function __construct(
        private readonly LibraryRepository  $libraryRepository,
        private readonly SeriesRepository   $seriesRepository,
        private readonly PartRepository     $partRepository,
        private readonly ProgressRepository $progressRepository,
        private readonly MetadataView       $metadataView,
    ) {
    }

    /**
     * @return array{continue: list<array<string, mixed>>, libraries: list<array{id: int, name: string, items: list<array<string, mixed>>}>}
     */
    public function get(User $user): array
    {
        return ['continue' => $this->toContinue($user), 'libraries' => $this->recentlyAdded()];
    }

    /**
     * @return list<array<string, mixed>> the series read last first
     */
    private function toContinue(User $user): array
    {
        $ids = $this->seriesRepository->findIdsToContinue($user, self::LIMIT);
        if ($ids === []) {
            return [];
        }
        $rows = [];
        foreach ($this->progressRepository->findBySeries($user, $ids) as $row) {
            $rows[$row['series']][] = $row;
        }
        $next = array_filter(array_map(self::next(...), $rows));
        $parts = $this->partRepository->findWithSeries(array_values(array_column($next, 'id')));
        $views = $this->metadataView->series(array_values(array_map(static fn (Part $part): Series => $part->getSeries(), $parts)), $this->partRepository->findFirst($ids));

        $items = [];
        foreach ($ids as $id) {
            $part = $parts[$next[$id]['id'] ?? 0] ?? null;
            if ($part !== null) {
                $items[] = $this->series($part->getSeries(), $views) + [
                    'part_id' => $part->getId(),
                    'label' => $part->getLabel(),
                    'page' => $next[$id]['page'] ?? 1,
                    'page_count' => $part->getPageCount(),
                    'last_read' => max(array_column($rows[$id], 'lastRead')),
                ];
            }
        }

        return $items;
    }

    /**
     * The part to go on with, by the same rule as SeriesView::toContinue(). That one needs the entity of every part.
     *
     * @param list<array{id: int, error: ?string, counted: bool, page: ?int, finished: ?bool, lastRead: ?\DateTimeImmutable}> $parts of
     *        one series, in their order
     *
     * @return array{id: int, page: ?int}|null
     */
    private static function next(array $parts): ?array
    {
        $isLeft = static fn (array $part): bool => $part['error'] === null && !$part['finished'];
        if (!array_any($parts, static fn (array $part): bool => $part['counted'] && $isLeft($part))) {
            return null;
        }
        $last = max(array_column($parts, 'lastRead'));
        $from = (int) array_find_key(array_reverse($parts, true), static fn (array $part): bool => $last !== null && $part['lastRead'] == $last);

        return array_find([...array_slice($parts, $from), ...array_slice($parts, 0, $from)], $isLeft);
    }

    /**
     * @return list<array{id: int, name: string, items: list<array<string, mixed>>}> without the libraries that have
     *         nothing
     */
    private function recentlyAdded(): array
    {
        $libraries = $series = [];
        foreach ($this->libraryRepository->findAll() as $library) {
            $libraries[$library->getId()] = ['id' => $library->getId(), 'name' => $library->getName(), 'items' => []];
            array_push($series, ...$this->seriesRepository->findBy(
                ['library' => $library, 'state' => DiskState::Present],
                ['updated' => \SortDirection::Descending, 'id' => \SortDirection::Descending],
                self::LIMIT,
            ));
        }
        $ids = array_map(static fn (Series $item): int => (int) $item->getId(), $series);
        $additions = $this->lastAdditions($ids);
        $single = $this->partRepository->findWithSeries(array_values(array_column(array_filter($additions, static fn (array $addition): bool => $addition['parts'] === 1), 'part')));
        $views = $this->metadataView->series($series, $this->partRepository->findFirst($ids));

        foreach ($series as $item) {
            $addition = $additions[$item->getId()] ?? null;
            if ($addition !== null) {
                $libraries[$item->getLibraryId()]['items'][] = $this->series($item, $views) + [
                    'parts_count' => $addition['parts'],
                    'volumes_count' => $addition['volumes'],
                    'label' => $addition['parts'] === 1 ? ($single[$addition['part']] ?? null)?->getLabel() : null,
                    'created' => $addition['created'],
                ];
            }
        }

        $newestFirst = static fn (array $a, array $b): int => $b['created'] <=> $a['created'];
        foreach ($libraries as &$library) {
            // `updated` also counts the parts that are missing now
            usort($library['items'], $newestFirst);
        }
        unset($library);
        $libraries = array_filter($libraries, static fn (array $library): bool => $library['items'] !== []);
        usort($libraries, static fn (array $a, array $b): int => $newestFirst($a['items'][0], $b['items'][0]));

        return $libraries;
    }

    /**
     * The parts added within a day of the newest one, for each series.
     *
     * @param list<int> $ids
     *
     * @return array<int, array{created: \DateTimeImmutable, parts: int, volumes: int, part: int}> by the id of the
     *         series; `created` is the one of the newest part
     */
    private function lastAdditions(array $ids): array
    {
        $additions = [];
        foreach ($this->partRepository->findAdditions($ids) as $row) {
            $id = $row['series'];
            $additions[$id] ??= ['created' => $row['created'], 'parts' => 0, 'volumes' => 0, 'part' => (int) $row['part']];
            if ($row['created'] >= $additions[$id]['created']->modify('-1 day')) {
                $additions[$id]['parts'] += (int) $row['parts'];
                $additions[$id]['volumes'] += (int) $row['volumes'];
            }
        }

        return $additions;
    }

    /**
     * @param array<int, array{cover_url: ?string}> $views see MetadataView::series()
     *
     * @return array{series_id: int, library_id: int, title: string, cover_url: ?string}
     */
    private function series(Series $series, array $views): array
    {
        $id = (int) $series->getId();

        return [
            'series_id' => $id,
            'library_id' => (int) $series->getLibraryId(),
            'title' => $series->getTitle(),
            'cover_url' => $views[$id]['cover_url'],
        ];
    }
}
