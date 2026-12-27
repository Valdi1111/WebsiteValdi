<?php

namespace App\AnimeBundle\Model;

/**
 * An episode as an anime page of a provider lists it, before its download link is resolved.
 */
readonly class ProviderEpisode
{
    public function __construct(
        /** The provider's number, before any season folder offset ("3", "12.5", "7-8") */
        public string $number,
        /** Relative URL of the episode page, as EpisodeDownload::getEpisodeUrl() stores it */
        public string $episodeUrl,
        /** The episode of the URL the page was read from */
        public bool   $current = false,
        /** @var list<string> relative URLs of the pages of the same episode in the other languages (AnimeUnity) */
        public array  $otherLanguageUrls = [],
    ) {
    }
}
