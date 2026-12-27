<?php

namespace App\AnimeBundle\Model;

/**
 * What an anime page of a provider lists: its episodes and the tracker ids of its anime. No download link is resolved.
 */
readonly class ProviderEpisodeList
{
    /**
     * @param list<ProviderEpisode> $episodes in the order of the page
     * @param list<TrackerIdentifier> $trackers the anime on the trackers, as the page links them
     * @param bool $partial the anime has other episodes, which the page has in another language only (AnimeUnity): an
     *                      episode that is not listed may exist anyway
     */
    public function __construct(
        public array $episodes,
        public array $trackers = [],
        public bool  $partial = false,
    ) {
    }

    /**
     * The id of the anime on $tracker, null when the page does not say it.
     */
    public function trackerId(string $tracker): ?int
    {
        return array_find($this->trackers, static fn(TrackerIdentifier $t): bool => $t->getTracker() === $tracker)?->getTrackerId();
    }
}
