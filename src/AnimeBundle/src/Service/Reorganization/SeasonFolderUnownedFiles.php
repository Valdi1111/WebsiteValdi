<?php

namespace App\AnimeBundle\Service\Reorganization;

use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Exception\InvalidEpisodeNumberException;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Reorganization\ReorganizationFile;
use App\AnimeBundle\Model\Reorganization\ReorganizationIssue;
use App\AnimeBundle\Model\Reorganization\ReorganizationUnownedFile;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Library\LibraryScanner;
use App\AnimeBundle\Service\SeasonGaps;

/**
 * The video files without record in the folder of a season folder that is edited (episodes added by hand): where each
 * one goes, and whether it is of the anime (see the bundle README, "Season folders"). No record is ever made for them.
 */
readonly class SeasonFolderUnownedFiles
{
    public function __construct(
        private EpisodeDownloadRepository $downloadRepository,
        private SeasonFolderRepository    $seasonFolderRepository,
        private ListAnimeRepository       $listAnimeRepository,
        private FolderEpisodeNumbers      $folderNumbers,
        private EpisodeNumberCalculator   $calculator,
        private LibraryScanner            $scanner,
        private LibraryFiles              $files,
    ) {
    }

    /**
     * @param SeasonFolder $season as it is now, before the edit
     * @param string $targetFolder normalized
     * @param int $shift added to the episode number of each file
     * @return list<ReorganizationUnownedFile> only the ones that would move or change name, in natural order
     */
    public function of(SeasonFolder $season, Library $targetLibrary, string $targetFolder, int $shift): array
    {
        $library = $season->getLibrary();
        $folder = LibraryScanner::normalizeFolder((string) $season->getFolder());
        if ($library === $targetLibrary && $folder === $targetFolder && $shift === 0) {
            return [];
        }

        $owned = [];
        $ownNumbers = [];
        $others = false;
        foreach ($this->downloadRepository->findByFolder($library, $folder) as $download) {
            if ($download->getState()?->isRejected()) {
                continue;
            }
            if ($download->getFile() !== null) {
                $owned[$download->getFile()] = true;
            }
            $trigger = $download->getTriggerTracker();
            if ($trigger?->getTracker() === $season->getTracker() && $trigger?->getTrackerId() === $season->getId()) {
                $ownNumbers = [...$ownNumbers, ...$download->getEpisodes() ?? []];
            } else {
                $others = true;
            }
        }
        $names = $this->folderNumbers->namesWithoutRecord($this->scanner->listFolder($library, $folder) ?? [], $owned);
        if ($names === []) {
            return [];
        }

        $range = $this->episodeRange($season, $folder, $ownNumbers, $others);
        $found = [];
        foreach ($names as $name) {
            $stat = $this->files->stat($library, $folder, $name);
            if ($stat === null) {
                continue;
            }
            $numbers = $this->calculator->parsePlausibleEpisodes($this->calculator->parseFileName($name)?->number);
            $obstacle = $this->files->canBeMoved($library, $folder, $name) ? null : new ReorganizationIssue(ReorganizationIssue::NOT_WRITABLE, 'The web server cannot write this file, so it cannot move it: check its permissions.');
            try {
                $numbering = $this->calculator->shiftFileName($name, $shift);
            } catch (InvalidEpisodeNumberException) {
                $numbering = null;
                $obstacle ??= new ReorganizationIssue(ReorganizationIssue::NEGATIVE_EPISODE, sprintf('The offset makes episode %s negative.', $this->calculator->formatEpisodeString($numbers)));
            }
            $file = new ReorganizationFile($library, $folder, $name, $targetLibrary, $targetFolder, $numbering?->getFile() ?? $name, $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime']);
            if (!$file->moves() && $numbers === []) {
                // The same folder, and no number to change
                continue;
            }
            $unowned = new ReorganizationUnownedFile(
                $file,
                $numbers === [] ? null : $this->calculator->formatEpisodeString($numbers),
                $numbering?->getEpisode(),
                $numbering?->getNumbers() ?? [],
                $range === true || (is_array($range) && $numbers !== [] && min($numbers) >= $range[0] && max($numbers) <= $range[1]),
                $obstacle,
            );
            if ($numbers === [] && $shift !== 0) {
                $unowned->addWarning(ReorganizationIssue::MISSING_MARKER, 'No episode number in the file name: the name is kept.');
            }
            $found[] = $unowned;
        }

        return $found;
    }

    /**
     * The episode numbers of the folder that are of this anime: from its first episode (as the missing episodes count it,
     * see SeasonGaps) to its last one, or to where the next anime of the folder starts. A film has its own folder, so
     * every file is of the film, unless another anime uses the folder too.
     *
     * @param list<int|float> $ownNumbers the episodes of its downloads in the folder
     * @param bool $others whether the folder has downloads of other anime
     * @return array{0: int|float, 1: int|float}|bool true: every file; false: none
     */
    private function episodeRange(SeasonFolder $season, string $folder, array $ownNumbers, bool $others): array|bool
    {
        $offset = (int) $season->getEpisodeOffset();
        $next = null;
        $sameStart = false;
        foreach ($this->seasonFolderRepository->findBy(['library' => $season->getLibrary(), 'folder' => $folder]) as $other) {
            if ($other->getFolder() !== $folder || ($other->getTracker() === $season->getTracker() && $other->getId() === $season->getId())) {
                continue;
            }
            $others = true;
            $sameStart = $sameStart || (int) $other->getEpisodeOffset() === $offset;
            if ((int) $other->getEpisodeOffset() > $offset) {
                $next = min($next ?? PHP_INT_MAX, (int) $other->getEpisodeOffset());
            }
        }
        if ($season->getLibrary() === Library::films) {
            return !$others;
        }

        $total = $this->listAnimeRepository->findOneBy(['tracker' => $season->getTracker(), 'id' => $season->getId()])?->getNumEpisodes() ?? 0;
        // Without downloads only the total and the offset say which episodes it has: not when another anime has the same offset
        if ($ownNumbers === [] && ($total === 0 || $sameStart)) {
            return false;
        }
        $last = max([$offset + $total, ...$ownNumbers]);

        return [
            $ownNumbers === [] ? $offset + 1 : SeasonGaps::firstEpisode($offset, $total, (int) min($ownNumbers), (int) max($ownNumbers)),
            $next === null ? $last : min($last, $next),
        ];
    }
}
