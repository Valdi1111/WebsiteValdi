<?php

namespace App\AnimeBundle\Service\Library;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\EpisodeRelease;
use App\AnimeBundle\Exception\AnimeLibraryBusyException;
use App\AnimeBundle\Exception\DownloadActionException;
use App\AnimeBundle\Exception\ReorganizationFileException;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\EpisodeReleaseRepository;
use App\AnimeBundle\Service\AnimeLibraryGuard;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use App\AnimeBundle\Service\Reorganization\LibraryFiles;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Deletes the record of a download, with its attempts and trackers, and its file only when asked (see "Deleting a
 * download" in the bundle README).
 */
class DownloadDeleter
{
    public function __construct(
        private readonly EntityManagerInterface    $entityManager,
        private readonly EpisodeDownloadRepository $downloadRepository,
        private readonly EpisodeReleaseRepository  $releaseRepository,
        private readonly EpisodeDownloadManager    $downloadManager,
        private readonly LibraryScanner            $scanner,
        private readonly LibraryFiles              $files,
        private readonly AnimeLibraryGuard         $guard,
        #[Target('anime.library')]
        private readonly LoggerInterface           $auditLogger,
    ) {
    }

    /**
     * @throws DownloadActionException when the download is running, or its file was to be deleted and cannot be
     * @throws AnimeLibraryBusyException when the guard stays busy, or a season folder operation waits for its recovery
     */
    public function delete(EpisodeDownload $download, bool $deleteFile): void
    {
        $this->guard->runOrFail(function () use ($download, $deleteFile): void {
            $this->entityManager->refresh($download);
            if ($this->downloadManager->isRunning($download)) {
                throw new DownloadActionException($download->getState() === EpisodeDownloadState::cancelled
                    ? EpisodeDownloadManager::STILL_STOPPING
                    : 'The episode is being downloaded right now: cancel the download first.');
            }

            $id = $download->getId();
            $unreachable = $this->scanner->unreachableReason($download->getLibrary());
            // The file first: when it cannot be deleted, the record that points to it stays
            $fileDeleted = $deleteFile && $this->deleteFile($download, $unreachable);
            if ($unreachable === null) {
                $this->downloadManager->discardPartials($download);
            }
            $this->rememberDeletion($download);
            $this->entityManager->remove($download);
            $this->entityManager->flush();

            $this->auditLogger->notice('Deleted the record of download #{id}: {path} ({file})', [
                'id' => $id,
                'path' => $download->getFile() === null ? (string) $download->getEpisodeUrl() : $download->getLibrary()->display((string) $download->getFolder(), $download->getFile()),
                'file' => $fileDeleted ? 'file deleted' : 'file not touched',
            ]);
        });
    }

    /**
     * @return bool false when there was no file to delete
     */
    private function deleteFile(EpisodeDownload $download, ?string $unreachable): bool
    {
        if ($download->getFolder() === null || $download->getFile() === null) {
            return false;
        }
        if ($unreachable !== null) {
            throw new DownloadActionException($unreachable);
        }
        $library = $download->getLibrary();
        $folder = LibraryScanner::normalizeFolder($download->getFolder());
        $file = $download->getFile();
        $path = $library->display($folder, $file);

        $entry = $this->scanner->isInsideLibrary($library, $folder) ? $this->scanner->listFolder($library, $folder)[$file] ?? null : null;
        if ($entry === null) {
            return false;
        }
        if ($entry->link) {
            throw new DownloadActionException(sprintf('%s is a symbolic link: delete the download without its file.', $path));
        }
        foreach ($this->downloadRepository->findByFolderAndFile($library, $download->getFolder(), $file) as $other) {
            if ($other->getId() !== $download->getId() && !$other->getState()?->isRejected()) {
                throw new DownloadActionException(sprintf('%s is also the file of download #%d: delete the download without its file.', $path, $other->getId()));
            }
        }
        try {
            $this->files->unlink($library, $folder, $file);
        } catch (ReorganizationFileException $e) {
            throw new DownloadActionException(sprintf('Nothing was deleted. %s', $e->getMessage()), previous: $e);
        }

        return true;
    }

    /**
     * No automatic download may bring the episode back: its page counts as handled for the 5-minute check, and its number
     * is kept for the day the provider republishes it with another page (EpisodeDownloadManager::wasDeleted()).
     */
    private function rememberDeletion(EpisodeDownload $download): void
    {
        $page = ['provider' => $download->getProvider(), 'episodeUrl' => $download->getEpisodeUrl()];
        $release = $this->releaseRepository->findOneBy($page);
        if ($release === null) {
            $release = new EpisodeRelease()->setProvider((string) $download->getProvider())->setEpisodeUrl((string) $download->getEpisodeUrl());
            $this->entityManager->persist($release);
        }
        $release->setDeletedEpisode($download->getOriginalEpisode());

        // For the other providers too. Not a refused download, since the episode comes from the provider of the series, nor
        // a dubbed one, since the automatic downloads are subtitled
        $series = $this->downloadManager->triggerIdentifier($download);
        if ($series !== null && !$download->getState()?->isRejected() && !EpisodeDownloadManager::isDubbed($download->getOriginalFile())) {
            $release->setDeletedSeries($series);
        }
    }
}
