<?php

namespace App\CoreBundle\Model\Metadata;

/**
 * The match and the metadata of a series, as the API answers them.
 */
final class SeriesMetadataView
{
    /**
     * @return array{match: ?array{mangabaka_id: int, url: string, manual: bool, links: list<array{name: string, url: string}>}, metadata: ?array<string, mixed>}
     */
    public static function of(?int $mangabakaId, ?SeriesMetadataInterface $metadata): array
    {
        return [
            'match' => $mangabakaId === null ? null : [
                'mangabaka_id' => $mangabakaId,
                'url' => MetadataSeries::url($mangabakaId),
                'manual' => $metadata?->isMatchManual() ?? false,
                'links' => self::links($metadata),
            ],
            'metadata' => $metadata === null || $metadata->isEmpty() ? null : [
                'description' => $metadata->getDescription(),
                'authors' => $metadata->getAuthors(),
                'artists' => $metadata->getArtists(),
                'genres' => $metadata->getGenres(),
                'status' => $metadata->getStatus(),
                'year' => $metadata->getYear(),
                'type' => $metadata->getType(),
                'content_rating' => $metadata->getContentRating(),
                'licensed' => $metadata->isLicensed(),
                'total_chapters' => $metadata->getTotalChapters(),
                'total_volumes' => $metadata->getTotalVolumes(),
                'rating' => $metadata->getRating(),
                'fetched' => $metadata->getFetched(),
                'locked' => $metadata->getLockedFields(),
            ],
        ];
    }

    /**
     * Its entries on the other sites. A novel is among the manga there.
     *
     * @return list<array{name: string, url: string}>
     */
    private static function links(?SeriesMetadataInterface $metadata): array
    {
        $links = [];
        if ($metadata?->getMalId() !== null) {
            $links[] = ['name' => 'MyAnimeList', 'url' => 'https://myanimelist.net/manga/' . $metadata->getMalId()];
        }
        if ($metadata?->getAnilistId() !== null) {
            $links[] = ['name' => 'AniList', 'url' => 'https://anilist.co/manga/' . $metadata->getAnilistId()];
        }

        return $links;
    }
}
