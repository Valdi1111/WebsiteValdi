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
 * Within one request each library is checked once and each folder is read once (also to find yt-dlp fragments); the
 * cache is dropped between requests (kernel.reset).
 */
class DownloadFileStatus implements ResetInterface
{
    /** @var array<string, bool> library value => readable */
    private array $reachable = [];
    /** @var array<string, array<string, LibraryEntry>|null> library value + "\0" + folder => names */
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
        $library = $download->getLibrary();
        $this->reachable[$library->value] ??= $this->scanner->unreachableReason($library) === null;
        if (!$this->reachable[$library->value]) {
            return LibraryFileStatus::unknown;
        }

        $folder = LibraryScanner::normalizeFolder($download->getFolder());
        $key = $library->value . "\0" . $folder;
        if (!array_key_exists($key, $this->folders)) {
            $this->folders[$key] = $this->scanner->listFolder($library, $folder);
        }

        return $this->scanner->fileStatus($this->folders[$key], (int) $download->getId(), $download->getFile());
    }

    public function reset(): void
    {
        $this->reachable = [];
        $this->folders = [];
    }
}
