<?php

namespace App\AnimeBundle\Service\Library;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\LibraryEntry;
use App\AnimeBundle\Model\Library\LibraryFileStatus;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Whether the file of a completed download is on disk, for the downloads table and detail.
 *
 * Within one request the library is checked once and each folder is read once (also to find yt-dlp fragments); the
 * cache is dropped between requests (kernel.reset).
 */
class DownloadFileStatus implements ResetInterface
{
    private ?bool $reachable = null;
    /** @var array<string, array<string, LibraryEntry>|null> */
    private array $folders = [];

    public function __construct(
        private readonly LibraryScanner $scanner,
    ) {
    }

    /**
     * Status of the file of a completed download; null for the other states (they have no file to check).
     */
    public function of(EpisodeDownload $download): ?LibraryFileStatus
    {
        if ($download->getState() !== EpisodeDownloadState::completed) {
            return null;
        }
        if ($download->getFolder() === null || $download->getFile() === null) {
            return LibraryFileStatus::missing;
        }
        $this->reachable ??= $this->scanner->unreachableReason() === null;
        if (!$this->reachable) {
            return LibraryFileStatus::unknown;
        }

        $folder = LibraryScanner::normalizeFolder($download->getFolder());
        if (!array_key_exists($folder, $this->folders)) {
            $this->folders[$folder] = $this->scanner->listFolder($folder);
        }

        return $this->scanner->fileStatus($this->folders[$folder], (int) $download->getId(), $download->getFile());
    }

    public function reset(): void
    {
        $this->reachable = null;
        $this->folders = [];
    }
}
