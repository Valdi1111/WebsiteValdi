<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Model\Metadata\MetadataSeries;
use App\CoreBundle\Model\Metadata\MetadataStatus;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Repository\PartMetadataRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;

/**
 * The metadata and the covers as the API answers them, to add to what SeriesView says of the series and of the parts.
 */
class MetadataView
{
    public function __construct(
        private readonly SeriesMetadataRepository $seriesMetadataRepository,
        private readonly PartMetadataRepository   $partMetadataRepository,
        private readonly CoverUrlGenerator        $coverUrlGenerator,
    ) {
    }

    /**
     * For a list of series, with one query.
     *
     * @param list<Series>     $series
     * @param array<int, Part> $first  the part whose first page is the cover of a series without another one, by the id
     *                                 of the series
     *
     * @return array<int, array{total_chapters: ?int, total_volumes: ?int, status: ?MetadataStatus, cover_url: ?string, cover_source: CoverSource}>
     *         by the id of the series, for each of them
     */
    public function series(array $series, array $first, string $filter = CoverUrlGenerator::FILTER_THUMB): array
    {
        $ids = array_map(static fn (Series $item): int => (int) $item->getId(), $series);
        $metadata = $this->seriesMetadataRepository->findBySeries($ids);

        $view = [];
        foreach ($ids as $id) {
            $row = $metadata[$id] ?? null;
            $page = $first[$id] ?? null;
            $view[$id] = [
                'total_chapters' => $row?->getTotalChapters(),
                'total_volumes' => $row?->getTotalVolumes(),
                'status' => $row?->getStatus(),
                'cover_url' => $this->coverUrlGenerator->stored($row, $filter) ?? ($page === null ? null : $this->coverUrlGenerator->url($page, $filter)),
                'cover_source' => $row?->getCoverSource() ?? CoverSource::Page,
            ];
        }

        return $view;
    }

    /**
     * For the page of a series. After series() it needs no query of its own.
     *
     * @return array{match: ?array{mangabaka_id: int, url: string, manual: bool}, metadata: ?array<string, mixed>}
     */
    public function detail(Series $series): array
    {
        $metadata = $this->seriesMetadataRepository->find($series->getId());
        $id = $series->getMangabakaId();

        return [
            'match' => $id === null ? null : ['mangabaka_id' => $id, 'url' => MetadataSeries::url($id), 'manual' => $metadata?->isMatchManual() ?? false],
            'metadata' => $metadata === null || $metadata->isEmpty() ? null : [
                'description' => $metadata->getDescription(),
                'authors' => $metadata->getAuthors(),
                'artists' => $metadata->getArtists(),
                'genres' => $metadata->getGenres(),
                'status' => $metadata->getStatus(),
                'year' => $metadata->getYear(),
                'type' => $metadata->getType(),
                'total_chapters' => $metadata->getTotalChapters(),
                'total_volumes' => $metadata->getTotalVolumes(),
                'rating' => $metadata->getRating(),
                'fetched' => $metadata->getFetched(),
                'locked' => $metadata->getLockedFields(),
            ],
        ];
    }

    /**
     * For a list of parts, with one query.
     *
     * @param list<Part> $parts
     *
     * @return array<int, array{locked: list<string>, release_date: ?string, has_description: bool, cover_url: ?string, cover_source: CoverSource}>
     *         by the id of the part, for each of them. `locked` has also the fields of Part
     */
    public function parts(array $parts, string $filter = CoverUrlGenerator::FILTER_THUMB): array
    {
        $metadata = $this->partMetadataRepository->findByParts(array_map(static fn (Part $part): int => (int) $part->getId(), $parts));

        $view = [];
        foreach ($parts as $part) {
            $row = $metadata[$part->getId()] ?? null;
            $view[(int) $part->getId()] = [
                'locked' => [...$part->getLockedFields(), ...$row?->getLockedFields() ?? []],
                'release_date' => $row?->getReleaseDate(),
                'has_description' => $row?->getDescription() !== null,
                'cover_url' => $this->coverUrlGenerator->stored($row, $filter) ?? $this->coverUrlGenerator->url($part, $filter),
                'cover_source' => $row?->getCoverSource() ?? CoverSource::Page,
            ];
        }

        return $view;
    }

    /**
     * What is written about one part.
     *
     * @return array{description: ?string, release_date: ?string, isbn: ?string, locked: list<string>}
     */
    public function part(Part $part): array
    {
        $metadata = $this->partMetadataRepository->find($part->getId());

        return [
            'description' => $metadata?->getDescription(),
            'release_date' => $metadata?->getReleaseDate(),
            'isbn' => $metadata?->getIsbn(),
            'locked' => $metadata?->getLockedFields() ?? [],
        ];
    }
}
