<?php

namespace App\AnimeBundle\Service\Reorganization;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Reorganization\TakenEpisodes;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Library\LibraryScanner;

/**
 * The episode numbers a season folder already uses, apart from one anime's own downloads (see the bundle README,
 * "Season folders"). One source for both readers, so that they never disagree:
 * - the "Continue" suggestions (SeasonFolderSuggester) start after the highest of them;
 * - the preview (SeasonFolderReorganizer) warns when the anime's numbers overlap them.
 *
 * Counted:
 * - every download record whose folder is exactly the folder (byte for byte), in any state but refused, the ones
 *   marked as removed included: their file is gone, but Plex still knows the episode;
 * - every video file of the folder that no record uses (not a link, not being downloaded), numbered from its last
 *   "marker + number" token ("_Ep_13").
 * Never the records of the anime itself, nor their files: otherwise an offset would grow at every "Apply". A file named
 * like one of the anime's records is the anime's too, even when its record points elsewhere (a file moved by hand).
 * A file of a refused record counts as a file without record: a refused download never wrote it.
 */
readonly class FolderEpisodeNumbers
{
    public function __construct(
        private EpisodeDownloadRepository $downloadRepository,
        private LibraryScanner            $scanner,
        private EpisodeNumberCalculator   $calculator,
    ) {
    }

    /**
     * @param Library $library the library of the folder
     * @param string $folder normalized ("/Show/Stagione 1")
     * @param list<EpisodeDownload> $own the anime's own downloads, refused ones included (never counted)
     * @return list<TakenEpisodes> records first (by id), then files without record (natural order of their names)
     */
    public function taken(Library $library, string $folder, array $own): array
    {
        $ownIds = [];
        $owned = [];
        foreach ($own as $download) {
            $ownIds[(int) $download->getId()] = true;
            if ($download->getFile() !== null) {
                $owned[$download->getFile()] = true;
            }
        }
        $taken = [];
        foreach ($this->downloadRepository->findByFolder($library, $folder) as $download) {
            if ($download->getState()?->isRejected()) {
                continue;
            }
            if ($download->getFile() !== null) {
                $owned[$download->getFile()] = true;
            }
            if (isset($ownIds[(int) $download->getId()])) {
                continue;
            }
            $numbers = $download->getEpisodes() ?: $this->calculator->parseEpisodes($download->getEpisode());
            if ($numbers === []) {
                continue;
            }
            $trigger = $download->getTriggerTracker();
            $taken[] = new TakenEpisodes(
                array_values($numbers),
                $download->getId(),
                $trigger?->getTracker(),
                $trigger?->getTrackerId(),
                (string) $download->getFile(),
                $download->getRemovedAt() !== null,
            );
        }

        $entries = $this->scanner->listFolder($library, $folder) ?? [];
        $names = array_map('strval', array_keys($entries));
        natcasesort($names);
        foreach ($names as $name) {
            if ($entries[$name]->link || !LibraryScanner::isVideoName($name) || isset($owned[$name]) || isset($entries[$name . '.part'])) {
                continue;
            }
            $numbers = $this->calculator->parseEpisodes($this->calculator->parseFileName($name)?->number);
            if ($numbers !== []) {
                // The name goes in preview messages, which are JSON: a name in another encoding must not break them
                $taken[] = new TakenEpisodes($numbers, null, null, null, mb_scrub($name, 'UTF-8'));
            }
        }

        return $taken;
    }

    /**
     * The highest number of $taken, or null when nothing is taken.
     *
     * @param list<TakenEpisodes> $taken
     */
    public static function highest(array $taken): int|float|null
    {
        $highest = null;
        foreach ($taken as $entry) {
            $max = $entry->max();
            if ($max !== null && ($highest === null || $max > $highest)) {
                $highest = $max;
            }
        }

        return $highest;
    }
}
