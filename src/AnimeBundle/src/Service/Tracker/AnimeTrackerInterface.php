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
     * Replaces the cached anime list with the one of the user on the tracker, in one transaction
     *
     * @return ListAnime[]
     * @throws CacheRefreshException
     */
    public function refreshAnimeCache(): array;

    public function getAnimeUrl(int $id): string;

    public function fetchAnimeTitle(int $id): TrackerMediaTitle;

    /**
     * An anime with its related anime (prequels, parents, sequels, …) from the tracker API.
     *
     * @throws TrackerApiException
     */
    public function fetchAnimeEntry(int $id): TrackerAnimeEntry;
}
