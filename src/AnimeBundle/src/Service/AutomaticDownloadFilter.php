<?php

namespace App\AnimeBundle\Service;

use App\AnimeBundle\Exception\AutomaticDownloadRefusedException;
use App\AnimeBundle\Model\ScrapedEpisode;
use App\AnimeBundle\Repository\ListAnimeRepository;

/**
 * Which anime are downloaded automatically (see the bundle README, "Automatic downloads"): the ones in the cached list
 * of the main tracker, with one of the statuses chosen in the Settings page.
 */
readonly class AutomaticDownloadFilter
{
    public function __construct(
        private AnimeSettings       $settings,
        private ListAnimeRepository $listRepository,
    ) {
    }

    /**
     * @throws AutomaticDownloadRefusedException
     */
    public function check(ScrapedEpisode $episode): void
    {
        $tracker = $this->settings->mainTracker();
        $status = null;
        foreach ($episode->getTrackers() as $identifier) {
            if ($identifier->is($tracker)) {
                $status = $this->listRepository->findOneBy(['id' => $identifier->getTrackerId(), 'tracker' => $tracker])?->getStatus();
            }
        }

        if (!in_array($status, $this->settings->downloadStatuses($tracker), true)) {
            throw AutomaticDownloadRefusedException::status($tracker, $status);
        }
    }
}
