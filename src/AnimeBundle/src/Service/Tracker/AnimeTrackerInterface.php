<?php

namespace App\AnimeBundle\Service\Tracker;

use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Exception\CacheRefreshException;
use App\AnimeBundle\Exception\TrackerApiException;
use App\AnimeBundle\Model\Tracker\TrackerAnimeEntry;
use App\AnimeBundle\Model\TrackerMediaTitle;

interface AnimeTrackerInterface
{
    /**
     * Unique identifier for the tracker (e.g. 'myanimelist', 'anilist')
     */
    public static function getTrackerName(): string;

    /**
     * Check if a series ID is tracked in this tracker's anime cache
     */
    public function existsInAnimeCache(int $id): bool;

    /**
     * Refresh anime cache from the remote provider
     *
     * @return ListAnime[]
     * @throws CacheRefreshException
     */
    public function refreshAnimeCache(): array;

    /**
     * Replaces the cached list of a type with the one of the user on the tracker, in one transaction. The bundle that
     * keeps the list gives its classes: the anime one is here (refreshAnimeCache()), the manga one in MangaBundle.
     *
     * @template T of object
     *
     * @param 'anime'|'manga' $type
     * @param class-string    $denormalizeClass an entry as the tracker answers it, with the #[Map] to its entity
     * @param class-string<T> $class            the entity, which has a tracker
     * @param string[]        $fields           what to ask of each entry, for the trackers that need it (MyAnimeList)
     * @return T[]
     * @throws CacheRefreshException
     */
    public function refreshCache(string $type, string $denormalizeClass, string $class, array $fields = []): array;

    public function getAnimeUrl(int $id): string;

    public function fetchAnimeTitle(int $id): TrackerMediaTitle;

    /**
     * An anime with its related anime (prequels, parents, sequels, …) from the tracker API.
     *
     * @throws TrackerApiException
     */
    public function fetchAnimeEntry(int $id): TrackerAnimeEntry;
}
