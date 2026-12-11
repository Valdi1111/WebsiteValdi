<?php

namespace App\AnimeBundle\Controller;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\EpisodeDownloadTracker;
use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\ListManga;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Exception\AnimeLibraryBusyException;
use App\AnimeBundle\Exception\AnimeUserFacingException;
use App\AnimeBundle\Exception\CacheAnimeNotFoundException;
use App\AnimeBundle\Exception\DownloadActionException;
use App\AnimeBundle\Exception\InvalidEpisodeNumberException;
use App\AnimeBundle\Exception\ProviderFetchException;
use App\AnimeBundle\Exception\ScrapeParsingException;
use App\AnimeBundle\Exception\SiteUnavailableException;
use App\AnimeBundle\Exception\UnsupportedTrackerException;
use App\AnimeBundle\Exception\UnsupportedWebsiteException;
use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Model\EpisodeDownloadResult;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\ListMangaRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\AnimeLibraryGuard;
use App\AnimeBundle\Service\AnimeStorage;
use App\AnimeBundle\Service\AnimeTrackerLocator;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use App\CoreBundle\Model\StandardTable\TableConfiguration;
use App\CoreBundle\Model\StandardTable\TableJoin;
use App\CoreBundle\Model\StandardTable\TableParameters;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER_ANIME', null, 'Access Denied.')]
#[Route('/api', name: 'api_', format: 'json')]
class ApiController extends AbstractController
{

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AnimeStorage           $animeStorage,
    )
    {
    }

    public function getFilesystem(): Filesystem
    {
        return $this->animeStorage;
    }

    #[Route('/{tracker}/season-folders/table', name: 'tracker_season_folders_table', methods: ['GET'])]
    public function apiSeasonFoldersTable(
        string                 $tracker,
        SeasonFolderRepository $foldersRepo,
        ListAnimeRepository    $listRepo,
        #[MapQueryString]
        TableParameters        $params
    ): Response
    {
        $config = new TableConfiguration(
            rootEntityClass: SeasonFolder::class,
            rootAlias: 'e',
            fieldMappings: [
                'id' => 'e.id',
                'tracker' => 'e.tracker',
                'folder' => 'e.folder',
                'episode_offset' => 'e.episodeOffset',
                'title' => 'a.title',
            ],
            joins: [
                TableJoin::left(
                    join: ListAnime::class,
                    alias: 'a',
                    condition: 'a.id = e.id AND a.tracker = e.tracker'
                ),
            ],
            queryModifier: fn($qb, $alias) => $qb
                ->andWhere("$alias.tracker = :fixedTracker")
                ->setParameter('fixedTracker', $tracker),
        );

        return $this->json([
            'rows' => $foldersRepo->getTableRows($params, $config),
            'count' => $foldersRepo->getTableCount($params, $config),
            'total_count' => $foldersRepo->getTableUnfilteredCount($config),
        ]);
    }

    #[Route('/{tracker}/season-folders/{id}', name: 'tracker_season_folders_id', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function apiSeasonFoldersId(
        #[MapEntity(mapping: ['id' => 'id', 'tracker' => 'tracker'], message: "Season not found.")]
        SeasonFolder $season
    ): Response
    {
        return $this->json($season);
    }

    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/{tracker}/season-folders', name: 'tracker_season_folders_add', methods: ['POST'])]
    public function apiSeasonFoldersAdd(
        string                    $tracker,
        #[MapRequestPayload]
        SeasonFolder              $season,
        SeasonFolderRepository    $seasonRepo,
        EpisodeDownloadRepository $downloadRepo,
        AnimeLibraryGuard         $guard,
        EpisodeDownloadManager    $downloadManager,
    ): Response
    {
        $season->setTracker($tracker);

        $this->runGuarded($guard, function () use ($season, $seasonRepo, $downloadRepo, $downloadManager): void {
            // Check uniqueness across both ID and tracker
            if ($seasonRepo->findOneBy(['id' => $season->getId(), 'tracker' => $season->getTracker()])) {
                throw AnimeUserFacingException::conflict('Season folder already exists for this tracker.');
            }
            if (!$this->getFilesystem()->directoryExists($season->getFolder())) {
                throw AnimeUserFacingException::conflict('Folder not found!');
            }

            // Move existing downloaded files for this series according to its tracker: check everything first,
            // so that nothing moves when one file cannot
            $moves = [];
            $destinations = [];
            $downloads = $downloadRepo->findByTracker(tracker: $season->getTracker(), trackerId: $season->getId());
            foreach ($downloads as $download) {
                if ($download->getFolder() === null || $download->getFolder() === $season->getFolder() || $download->getFile() === null) {
                    continue;
                }
                if (isset($destinations[$download->getFile()])) {
                    throw AnimeUserFacingException::conflict(sprintf('Downloads #%d and #%d have the same file name %s: nothing was moved.', $destinations[$download->getFile()], $download->getId(), $download->getFile()));
                }
                $destinations[$download->getFile()] = $download->getId();
                if ($downloadManager->isRunning($download)) {
                    throw AnimeUserFacingException::conflict(sprintf('Download #%d is running: retry when it has finished.', $download->getId()));
                }
                $oldEpisodePath = Path::join($download->getFolder(), $download->getFile());
                $newEpisodePath = Path::join($season->getFolder(), $download->getFile());
                if ($this->getFilesystem()->fileExists($oldEpisodePath) && $this->getFilesystem()->fileExists($newEpisodePath)) {
                    throw AnimeUserFacingException::conflict(sprintf('%s already exists: nothing was moved.', $newEpisodePath));
                }
                $moves[] = [$download, $oldEpisodePath, $newEpisodePath];
            }

            $this->entityManager->persist($season);
            foreach ($moves as [$download, $oldEpisodePath, $newEpisodePath]) {
                $download->setFolder($season->getFolder());
                if ($this->getFilesystem()->fileExists($oldEpisodePath)) {
                    $this->getFilesystem()->move($oldEpisodePath, $newEpisodePath);
                }
            }

            $this->entityManager->flush();
        });

        return $this->json($season);
    }

    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/{tracker}/season-folders/{id}', name: 'tracker_season_folders_id_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function apiSeasonFoldersDelete(
        #[MapEntity(mapping: ['id' => 'id', 'tracker' => 'tracker'], message: "Season not found.")]
        SeasonFolder      $season,
        AnimeLibraryGuard $guard,
    ): Response
    {
        $this->runGuarded($guard, function () use ($season): void {
            $this->entityManager->remove($season);
            $this->entityManager->flush();
        });

        return $this->json(['id' => $season->getId(), 'tracker' => $season->getTracker()]);
    }

    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/{tracker}/season-folders/{id}/downloads', name: 'tracker_season_folders_id_downloads', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function apiSeasonFoldersIdDownloads(
        string $tracker,
        int $id,
        EpisodeDownloadRepository $downloadRepo
    ): Response
    {
        $downloads = array_map(
            fn(EpisodeDownload $download) => [
                // Downloads without link yet, or refused, have no folder or file
                "file_exists" => $download->getFolder() !== null && $download->getFile() !== null
                    && $this->getFilesystem()->fileExists(Path::join($download->getFolder(), $download->getFile())),
                "download" => $download,
            ],
            $downloadRepo->findByTracker(
                tracker: $tracker,
                trackerId: $id,
            ),
        );
        return $this->json($downloads);
    }

    #[Route('/{tracker}/list-anime/table', name: 'tracker_list_anime_table', methods: ['GET'])]
    public function apiListAnimeTable(
        string              $tracker,
        ListAnimeRepository $listRepo,
        #[MapQueryString]
        TableParameters     $params
    ): Response
    {
        $config = new TableConfiguration(
            rootEntityClass: ListAnime::class,
            rootAlias: 'e',
            fieldMappings: [
                'id' => 'e.id',
                'tracker' => 'e.tracker',
                'title' => 'e.title',
                'title_en' => 'e.titleEn',
                'num_episodes' => 'e.numEpisodes',
                'status' => 'e.status',
                'media_type' => 'e.mediaType',
                'nsfw' => 'e.nsfw',
            ],
            queryModifier: fn($qb, $alias) => $qb
                ->andWhere("$alias.tracker = :fixedTracker")
                ->setParameter('fixedTracker', $tracker),
        );

        return $this->json([
            'rows' => $listRepo->getTableRows($params, $config),
            'count' => $listRepo->getTableCount($params, $config),
            'total_count' => $listRepo->getTableUnfilteredCount($config),
        ]);
    }

    #[Route('/{tracker}/list-anime/{id}', name: 'tracker_list_anime_id', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function apiListAnimeId(
        #[MapEntity(mapping: ['id' => 'id', 'tracker' => 'tracker'], message: "Anime not found.")]
        ListAnime $anime
    ): Response
    {
        return $this->json($anime);
    }

    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/{tracker}/list-anime/refresh', name: 'tracker_list_anime_refresh', methods: ['POST'])]
    public function apiListAnimeRefresh(
        string              $tracker,
        MessageBusInterface $bus
    ): Response
    {
        $bus->dispatch(new RedispatchMessage(new RunCommandMessage("anime:cache-refresh anime --tracker $tracker"), 'core_async'));
        return $this->json(['ok' => true]);
    }

    #[Route('/{tracker}/list-manga/table', name: 'tracker_list_manga_table', methods: ['GET'])]
    public function apiListMangaTable(
        string              $tracker,
        ListMangaRepository $listRepo,
        #[MapQueryString]
        TableParameters     $params
    ): Response
    {
        $config = new TableConfiguration(
            rootEntityClass: ListManga::class,
            rootAlias: 'e',
            fieldMappings: [
                'id' => 'e.id',
                'tracker' => 'e.tracker',
                'title' => 'e.title',
                'title_en' => 'e.titleEn',
                'num_volumes' => 'e.numVolumes',
                'num_chapters' => 'e.numChapters',
                'status' => 'e.status',
                'media_type' => 'e.mediaType',
                'nsfw' => 'e.nsfw',
            ],
            queryModifier: fn($qb, $alias) => $qb
                ->andWhere("$alias.tracker = :fixedTracker")
                ->setParameter('fixedTracker', $tracker),
        );

        return $this->json([
            'rows' => $listRepo->getTableRows($params, $config),
            'count' => $listRepo->getTableCount($params, $config),
            'total_count' => $listRepo->getTableUnfilteredCount($config),
        ]);
    }

    #[Route('/{tracker}/list-manga/{id}', name: 'tracker_list_manga_id', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function apiListMangaId(
        #[MapEntity(mapping: ['id' => 'id', 'tracker' => 'tracker'], message: "Manga not found.")]
        ListManga $manga
    ): Response
    {
        return $this->json($manga);
    }

    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/{tracker}/list-manga/refresh', name: 'tracker_list_manga_refresh', methods: ['POST'])]
    public function apiListMangaRefresh(
        string              $tracker,
        MessageBusInterface $bus
    ): Response
    {
        $bus->dispatch(new RedispatchMessage(new RunCommandMessage("anime:cache-refresh manga --tracker $tracker"), 'core_async'));
        return $this->json(['ok' => true]);
    }

    #[Route('/downloads/table', name: 'downloads_table', methods: ['GET'])]
    public function apiDownloadsTable(
        EpisodeDownloadRepository $episodeRepo,
        #[MapQueryString]
        TableParameters           $params
    ): Response
    {
        $config = new TableConfiguration(
            rootEntityClass: EpisodeDownload::class,
            rootAlias: 'e',
            fieldMappings: [
                'id' => 'e.id',
                'provider' => 'e.provider',
                'tracker' => 'dt.tracker',
                'tracker_id' => 'dt.trackerId',
                'episode_url' => 'e.episodeUrl',
                'folder' => 'e.folder',
                'file' => 'e.file',
                'episode' => 'e.episode',
                'started' => 'e.started',
                'completed' => 'e.completed',
                'state' => 'e.state',
            ],
            joins: [
                'a' => 'e.attempts',
                'trackers' => 'e.trackers',
                TableJoin::left(
                    join: EpisodeDownloadTracker::class,
                    alias: 'dt',
                    condition: 'dt.episodeDownload = e AND dt.isTrigger = true'
                ),
            ],
            fetchJoins: ['a', 'trackers'],
            hydrateObjects: true,
            rowTransformer: function (array $row, EpisodeDownload $entity): array {
                // Include last attempt details for easy error inspection in UI tables
                $lastAttempt = $entity->getLastAttempt();
                $row['last_error'] = $this->lastError($entity);
                $row['attempts_count'] = $entity->getAttempts()->count();
                // Automatic retry waiting for its time (the download stays in its error state meanwhile)
                $row['next_retry_at'] = $lastAttempt?->getState() === EpisodeDownloadState::created ? $lastAttempt->getScheduledAt() : null;
                $row['retry_index'] = $lastAttempt?->getRetryIndex() ?? 0;

                // Serialize linked trackers into a dictionary map { "myanimelist": 123, ... }
                $trackersMap = [];
                foreach ($entity->getTrackers() as $t) {
                    $trackersMap[$t->getTracker()] = $t->getTrackerId();
                }
                $row['trackers'] = $trackersMap;

                return $row;
            }
        );

        return $this->json([
            'rows' => $episodeRepo->getTableRows($params, $config),
            'count' => $episodeRepo->getTableCount($params, $config),
            'total_count' => $episodeRepo->getTableUnfilteredCount($config),
        ]);
    }

    /**
     * Scrape a page and queue its episodes. Answers one result per episode: {outcome, message, download}.
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/downloads', name: 'downloads_add', methods: ['POST'])]
    public function apiDownloadsAdd(
        #[MapRequestPayload]
        EpisodeDownloadRequest $downloadReq,
        EpisodeDownloadManager $downloadManager
    ): Response
    {
        try {
            $results = $downloadManager->processDownloadRequest($downloadReq, wait: false);
        } catch (UnsupportedWebsiteException $e) {
            throw AnimeUserFacingException::badRequest("No service has been found for the given url.", $e);
        } catch (CacheAnimeNotFoundException|InvalidEpisodeNumberException $e) {
            throw AnimeUserFacingException::badRequest($e->getMessage(), $e);
        } catch (AnimeLibraryBusyException $e) {
            throw AnimeUserFacingException::conflict($e->getMessage(), $e);
        } catch (SiteUnavailableException|ProviderFetchException|ScrapeParsingException $e) {
            throw AnimeUserFacingException::badGateway('The provider page could not be read: ' . $e->getMessage(), $e);
        }

        return $this->json(array_map($this->resultPayload(...), $results));
    }

    /**
     * One download with its attempts. "running" tells whether a process holds the download lock (null when the
     * library guard is busy); a "downloading" download that is not running was interrupted.
     */
    #[Route('/downloads/{download}', name: 'downloads_id', requirements: ['download' => '\d+'], methods: ['GET'])]
    public function apiDownloadsId(
        #[MapEntity(message: "Download not found.")] EpisodeDownload $download,
        AnimeLibraryGuard                                            $guard,
        EpisodeDownloadManager                                       $downloadManager,
    ): Response
    {
        $running = null;
        if ($download->getState() === EpisodeDownloadState::downloading) {
            try {
                $running = $guard->runOrFail(fn(): bool => $downloadManager->isRunning($download), 2.0);
            } catch (AnimeLibraryBusyException) {
                $running = null;
            }
        }

        return $this->json([
            "download" => $download,
            "attempts" => $download->getAttempts()->toArray(),
            "running" => $running,
            "interrupted" => $running === false,
        ]);
    }

    #[Route('/{tracker}/anime-title/{id}', name: 'tracker_anime_title', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function apiAnimeTitle(
        string           $tracker,
        int              $id,
        AnimeTrackerLocator $trackerLocator
    ): Response {
        try {
            $t = $trackerLocator->get($tracker);
        } catch (UnsupportedTrackerException $e) {
            throw $this->createNotFoundException("Tracker '$tracker' not found.");
        }

        return $this->json($t->fetchAnimeTitle($id));
    }

    #[Route('/{tracker}/manga-title/{id}', name: 'tracker_manga_title', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function apiMangaTitle(
        string           $tracker,
        int              $id,
        AnimeTrackerLocator $trackerLocator
    ): Response {
        try {
            $t = $trackerLocator->get($tracker);
        } catch (UnsupportedTrackerException $e) {
            throw $this->createNotFoundException("Tracker '$tracker' not found.");
        }

        return $this->json($t->fetchMangaTitle($id));
    }

    /**
     * Manual retry: answers {outcome, message, download}; 409 while it runs or when it was rejected.
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/downloads/{download}/retry', name: 'downloads_id_retry', requirements: ['download' => '\d+'], methods: ['POST'])]
    public function apiDownloadsIdRetry(
        #[MapEntity(message: "Download not found.")] EpisodeDownload $download,
        EpisodeDownloadManager                                       $downloadManager
    ): Response
    {
        try {
            $result = $downloadManager->retryDownload($download, wait: false);
        } catch (DownloadActionException|AnimeLibraryBusyException $e) {
            throw AnimeUserFacingException::conflict($e->getMessage(), $e);
        }

        return $this->json($this->resultPayload($result));
    }

    /**
     * "Switch provider and download": accept a download refused because its series followed another provider.
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/downloads/{download}/switch-provider', name: 'downloads_id_switch_provider', requirements: ['download' => '\d+'], methods: ['POST'])]
    public function apiDownloadsIdSwitchProvider(
        #[MapEntity(message: "Download not found.")] EpisodeDownload $download,
        EpisodeDownloadManager                                       $downloadManager
    ): Response
    {
        try {
            $result = $downloadManager->switchProvider($download, wait: false);
        } catch (DownloadActionException|AnimeLibraryBusyException $e) {
            throw AnimeUserFacingException::conflict($e->getMessage(), $e);
        } catch (InvalidEpisodeNumberException $e) {
            throw AnimeUserFacingException::badRequest($e->getMessage(), $e);
        }

        return $this->json($this->resultPayload($result));
    }

    /**
     * @return array{outcome: string, message: ?string, download: EpisodeDownload}
     */
    private function resultPayload(EpisodeDownloadResult $result): array
    {
        return [
            'outcome' => $result->getOutcome()->value,
            'message' => $result->getMessage(),
            'download' => $result->getDownload(),
        ];
    }

    /**
     * Error of the last finished attempt (a scheduled retry has none yet).
     */
    private function lastError(EpisodeDownload $download): ?string
    {
        foreach (array_reverse($download->getAttempts()->toArray()) as $attempt) {
            if ($attempt->getErrorMessage() !== null) {
                return $attempt->getErrorMessage();
            }
            if ($attempt->getState() !== EpisodeDownloadState::created) {
                return null;
            }
        }

        return null;
    }

    /**
     * Run $operation holding the library guard; 409 when another operation keeps it busy.
     */
    private function runGuarded(AnimeLibraryGuard $guard, callable $operation): mixed
    {
        try {
            return $guard->runOrFail($operation);
        } catch (AnimeLibraryBusyException $e) {
            throw AnimeUserFacingException::conflict($e->getMessage(), $e);
        }
    }

}
