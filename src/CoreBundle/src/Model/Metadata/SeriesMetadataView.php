<?php

namespace App\CoreBundle\Model\Metadata;

/**
 * The match and the metadata of a series, as the API answers them.
 */
final class SeriesMetadataView
{
    /**
     * @return array{match: ?array{mangabaka_id: int, url: string, manual: bool}, metadata: ?array<string, mixed>}
     */
    public static function of(?int $mangabakaId, ?SeriesMetadataInterface $metadata): array
    {
        return [
            'match' => $mangabakaId === null ? null : ['mangabaka_id' => $mangabakaId, 'url' => MetadataSeries::url($mangabakaId), 'manual' => $metadata?->isMatchManual() ?? false],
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
}
