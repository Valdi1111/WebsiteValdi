<?php

namespace App\AnimeBundle\Controller;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\EpisodeDownloadTracker;
use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\ListManga;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Entity\SeasonFolderOperation;
use App\AnimeBundle\Exception\ReorganizationConflictException;
use App\AnimeBundle\Exception\ReorganizationFailedException;
use App\AnimeBundle\Exception\LibraryFixConflictException;
use App\AnimeBundle\Model\Api\DownloadDeleteInput;
use App\AnimeBundle\Model\Api\LibraryRelinkInput;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Api\LibraryRemovedInput;
use App\AnimeBundle\Model\Api\MissingEpisodesInput;
use App\AnimeBundle\Model\Api\SeasonFolderDeleteInput;
use App\AnimeBundle\Model\Api\SeasonFolderInput;
use App\AnimeBundle\Model\Reorganization\ReorganizationKind;
use App\AnimeBundle\Model\Reorganization\ReorganizationRequest;
use App\AnimeBundle\Model\SeasonGaps\SeasonGapsReport;
use App\AnimeBundle\Model\Tracker\SeasonOneSuggestion;
use App\AnimeBundle\Service\MissingEpisodesFinder;
use App\AnimeBundle\Service\SeasonOneResolver;
use App\AnimeBundle\Service\SeasonFolderDetails;
use App\AnimeBundle\Service\SeasonGaps;
use App\AnimeBundle\Service\Reorganization\SeasonFolderReorganizer;
use App\AnimeBundle\Service\Reorganization\SeasonFolderSuggester;
use App\AnimeBundle\Exception\AnimeLibraryBusyException;
use App\AnimeBundle\Exception\AnimeUserFacingException;
use App\AnimeBundle\Exception\AutomaticDownloadRefusedException;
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
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\Library\AnimeLibraryChecker;
use App\AnimeBundle\Service\Library\DownloadDeleter;
use App\AnimeBundle\Service\Library\LibraryRelinker;
use App\AnimeBundle\Service\Library\LibraryRemovedMarks;
use App\AnimeBundle\Service\Library\DownloadFileStatus;
use App\AnimeBundle\Service\AnimeTrackerLocator;
use App\AnimeBundle\Service\Tracker\AniListTracker;
use App\AnimeBundle\Service\Tracker\MyAnimeListTracker;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use App\CoreBundle\Model\StandardTable\TableConfiguration;
use App\CoreBundle\Model\StandardTable\TableJoin;
use App\CoreBundle\Model\StandardTable\TableParameters;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER_ANIME', null, 'Access Denied.')]
#[Route('/api', name: 'api_', format: 'json')]
class ApiController extends AbstractController
{

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    )
    {
    }

    #[Route('/{tracker}/season-folders/table', name: 'tracker_season_folders_table', methods: ['GET'])]
    public function apiSeasonFoldersTable(
        string                 $tracker,
        SeasonFolderRepository $foldersRepo,
        SeasonGaps             $gaps,
        #[MapQueryString]
        TableParameters        $params
    ): Response
    {
        // The missing episodes are computed, not a column: every season folder of the tracker at once (three queries),
        // then the filter on them becomes a list of ids
        $reports = $gaps->forTracker($tracker);
        $withMissing = $this->takeMissingFilter($params, $reports);

        $config = fn(?array $ids = null): TableConfiguration => new TableConfiguration(
            rootEntityClass: SeasonFolder::class,
            rootAlias: 'e',
            fieldMappings: [
                'id' => 'e.id',
                'tracker' => 'e.tracker',
                'library' => 'e.library',
                'folder' => 'e.folder',
                'episode_offset' => 'e.episodeOffset',
                'parts' => 'e.parts',
                'title' => 'a.title',
            ],
            joins: [
                TableJoin::left(
                    join: ListAnime::class,
                    alias: 'a',
                    condition: 'a.id = e.id AND a.tracker = e.tracker'
                ),
            ],
            // {count, episodes, own}: how many episodes the folder misses, which ones, how many of this anime; null for a film
            rowTransformer: static fn(array $row): array => [...$row, 'missing' => ($reports[$row['id']] ?? null)?->summaryFor($row['id'])],
            queryModifier: self::ofTracker($tracker, $ids),
        );

        return $this->json([
            'rows' => $foldersRepo->getTableRows($params, $config($withMissing)),
            'count' => $foldersRepo->getTableCount($params, $config($withMissing)),
            'total_count' => $foldersRepo->getTableUnfilteredCount($config()),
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

    /**
     * What the season folder detail shows beyond the record: {season, title, shared, plexmatch, missing, downloads} (see
     * the README, "Detail views"). The record route above stays as it is: it is also the lookup of the season folder
     * buttons (404 = the anime has no season folder), and must stay cheap.
     */
    #[Route('/{tracker}/season-folders/{id}/details', name: 'tracker_season_folders_id_details', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function apiSeasonFoldersIdDetails(string $tracker, int $id, SeasonFolderDetails $details): Response
    {
        $payload = $details->details($tracker, $id);
        if ($payload === null) {
            throw $this->createNotFoundException('Season not found.');
        }

        return $this->json($payload);
    }

    /**
     * The missing episodes of an anime of the cached list, with or without season folder (see the README, "Missing
     * episodes"): {missing}, null for an anime whose list status is not downloaded automatically, as in the list table.
     */
    #[Route('/{tracker}/anime/{id}/missing-episodes', name: 'tracker_anime_id_missing_episodes', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function apiAnimeIdMissingEpisodes(string $tracker, int $id, ListAnimeRepository $listRepo, AnimeSettings $settings, SeasonFolderDetails $details): Response
    {
        $status = $listRepo->findOneBy(['tracker' => $tracker, 'id' => $id])?->getStatus();

        return $this->json(['missing' => in_array($status, $settings->downloadStatuses($tracker), true) ? $details->animeGaps($tracker, $id)?->toArray() : null]);
    }

    /**
     * Look for the missing episodes of an anime on its provider page, for "Download missing" (see the README, "Missing
     * episodes"): the episode URLs to give to "Add download", and the episodes the page does not have. Reads one page
     * (the one of the latest accepted download, or "url") and resolves no download link; nothing changes.
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/{tracker}/anime/{id}/missing-episodes', name: 'tracker_anime_id_missing_episodes_search', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function apiAnimeIdMissingEpisodesSearch(
        string                $tracker,
        int                   $id,
        #[MapRequestPayload]
        MissingEpisodesInput  $input,
        MissingEpisodesFinder $finder,
    ): Response
    {
        try {
            $payload = $finder->find($tracker, $id, $input->url);
        } catch (UnsupportedWebsiteException $e) {
            throw AnimeUserFacingException::badRequest('No service has been found for the given url.', $e);
        }

        return $this->json($payload ?? throw $this->createNotFoundException('Anime not found.'));
    }

    /**
     * Downloads of an anime, whatever tracker triggered them: {total, by_state, recent, limit} (see the README,
     * "Detail views"). The anime does not need to be in the cached list.
     */
    #[Route('/{tracker}/anime/{id}/downloads', name: 'tracker_anime_id_downloads', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function apiAnimeIdDownloads(string $tracker, int $id, AnimeTrackerLocator $trackers, SeasonFolderDetails $details): Response
    {
        if (!$trackers->has($tracker)) {
            throw $this->createNotFoundException("Tracker '$tracker' not found.");
        }

        return $this->json($details->downloadsSummary($tracker, $id, false));
    }

    /**
     * Folder and offset suggestions of the season folder dialog for an anime, with or without a season folder:
     * {first_episode, provider_name, series_folders, suggestions, tracker_error, unreachable} (see the README, "Season
     * folder suggestions"). Admin only, like the dialog. It reads the tracker (cached) and the library without the
     * library guard: the preview checks everything again.
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/{tracker}/anime/{id}/season-folder-suggestions', name: 'tracker_anime_id_season_folder_suggestions', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function apiAnimeIdSeasonFolderSuggestions(string $tracker, int $id, AnimeTrackerLocator $trackers, SeasonFolderSuggester $suggester): Response
    {
        if (!$trackers->has($tracker)) {
            throw $this->createNotFoundException("Tracker '$tracker' not found.");
        }

        return $this->json($suggester->suggest($tracker, $id));
    }

    /**
     * Preview of a new season folder: what happens to every download of the anime (see the README, "Season folders").
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/{tracker}/season-folders/preview', name: 'tracker_season_folders_preview', methods: ['POST'])]
    public function apiSeasonFoldersPreview(
        string                  $tracker,
        #[MapRequestPayload]
        SeasonFolderInput       $input,
        SeasonFolderReorganizer $reorganizer,
        SeasonOneResolver       $seasonOne,
    ): Response
    {
        $suggestion = $this->seasonOne($seasonOne, $tracker, $input->id, $input);

        return $this->preview($reorganizer, $this->createRequest($tracker, $input, $suggestion), $suggestion);
    }

    /**
     * Create a season folder, moving and renumbering the anime's downloads as previewed (body with "fingerprint").
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/{tracker}/season-folders', name: 'tracker_season_folders_add', methods: ['POST'])]
    public function apiSeasonFoldersAdd(
        string                  $tracker,
        #[MapRequestPayload]
        SeasonFolderInput       $input,
        SeasonFolderReorganizer $reorganizer,
        SeasonOneResolver       $seasonOne,
    ): Response
    {
        $suggestion = $this->seasonOne($seasonOne, $tracker, $input->id, $input, onlyWithoutTitle: true);

        return $this->execute($reorganizer, $this->createRequest($tracker, $input, $suggestion), $input->fingerprint);
    }

    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/{tracker}/season-folders/{id}/preview', name: 'tracker_season_folders_id_preview', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function apiSeasonFoldersIdPreview(
        #[MapEntity(mapping: ['id' => 'id', 'tracker' => 'tracker'], message: "Season not found.")]
        SeasonFolder            $season,
        #[MapRequestPayload]
        SeasonFolderInput       $input,
        SeasonFolderReorganizer $reorganizer,
        SeasonOneResolver       $seasonOne,
    ): Response
    {
        $suggestion = $this->seasonOne($seasonOne, $season->getTracker(), $season->getId(), $input);

        return $this->preview($reorganizer, $this->editRequest($season, $input, $suggestion), $suggestion);
    }

    /**
     * Change folder and/or offset of a season folder, moving and renumbering as previewed (body with "fingerprint").
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/{tracker}/season-folders/{id}', name: 'tracker_season_folders_id_edit', requirements: ['id' => '\d+'], methods: ['PUT'])]
    public function apiSeasonFoldersIdEdit(
        #[MapEntity(mapping: ['id' => 'id', 'tracker' => 'tracker'], message: "Season not found.")]
        SeasonFolder            $season,
        #[MapRequestPayload]
        SeasonFolderInput       $input,
        SeasonFolderReorganizer $reorganizer,
        SeasonOneResolver       $seasonOne,
    ): Response
    {
        $suggestion = $this->seasonOne($seasonOne, $season->getTracker(), $season->getId(), $input, onlyWithoutTitle: true);

        return $this->execute($reorganizer, $this->editRequest($season, $input, $suggestion), $input->fingerprint);
    }

    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/{tracker}/season-folders/{id}/delete-preview', name: 'tracker_season_folders_id_delete_preview', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function apiSeasonFoldersIdDeletePreview(
        #[MapEntity(mapping: ['id' => 'id', 'tracker' => 'tracker'], message: "Season not found.")]
        SeasonFolder            $season,
        #[MapRequestPayload]
        SeasonFolderDeleteInput $input,
        SeasonFolderReorganizer $reorganizer,
    ): Response
    {
        return $this->preview($reorganizer, $this->deleteRequest($season, $input));
    }

    /**
     * Delete a season folder: "keep" leaves the files where they are, "temp" moves them back to the temp folder with
     * the provider names, as previewed (body with "fingerprint"). A POST: some proxies drop the body of a DELETE.
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/{tracker}/season-folders/{id}/delete', name: 'tracker_season_folders_id_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function apiSeasonFoldersIdDelete(
        #[MapEntity(mapping: ['id' => 'id', 'tracker' => 'tracker'], message: "Season not found.")]
        SeasonFolder            $season,
        #[MapRequestPayload]
        SeasonFolderDeleteInput $input,
        SeasonFolderReorganizer $reorganizer,
    ): Response
    {
        return $this->execute($reorganizer, $this->deleteRequest($season, $input), $input->fingerprint);
    }

    /**
     * The season folder operation left half done, if any: {pending: null|{id, kind, tracker, tracker_id, state,
     * created, error, files}}.
     */
    #[Route('/season-folder-operations/pending', name: 'season_folder_operations_pending', methods: ['GET'])]
    public function apiSeasonFolderOperationsPending(SeasonFolderReorganizer $reorganizer): Response
    {
        return $this->json(['pending' => $this->operationPayload($reorganizer->pendingOperation())]);
    }

    /**
     * Complete or undo the season folder operation left half done: {operation, problems}.
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/season-folder-operations/pending/recover', name: 'season_folder_operations_pending_recover', methods: ['POST'])]
    public function apiSeasonFolderOperationsRecover(SeasonFolderReorganizer $reorganizer): Response
    {
        try {
            $result = $reorganizer->recoverPending();
        } catch (AnimeLibraryBusyException $e) {
            throw AnimeUserFacingException::conflict($e->getMessage(), $e);
        }

        return $this->json([
            'operation' => $this->operationPayload($result[0] ?? null),
            'problems' => $result[1] ?? [],
        ]);
    }

    #[Route('/{tracker}/list-anime/table', name: 'tracker_list_anime_table', methods: ['GET'])]
    public function apiListAnimeTable(
        string              $tracker,
        ListAnimeRepository $listRepo,
        SeasonGaps          $gaps,
        AnimeSettings       $settings,
        #[MapQueryString]
        TableParameters     $params
    ): Response
    {
        // As in the season folders table, but only for the anime that are downloaded automatically
        $reports = $gaps->forList($tracker, $settings->downloadStatuses($tracker));
        $withMissing = $this->takeMissingFilter($params, $reports);

        $config = static fn(?array $ids = null): TableConfiguration => new TableConfiguration(
            rootEntityClass: ListAnime::class,
            rootAlias: 'e',
            fieldMappings: [
                'id' => 'e.id',
                'tracker' => 'e.tracker',
                'title' => 'e.title',
                'title_en' => 'e.titleEn',
                'num_episodes' => 'e.numEpisodes',
                'num_episodes_watched' => 'e.numEpisodesWatched',
                'score' => 'e.score',
                'status' => 'e.status',
                'media_type' => 'e.mediaType',
                'nsfw' => 'e.nsfw',
            ],
            // {count, episodes, own}: null for an anime that is not downloaded automatically, or a film
            rowTransformer: static fn(array $row): array => [...$row, 'missing' => ($reports[$row['id']] ?? null)?->summaryFor($row['id'])],
            queryModifier: self::ofTracker($tracker, $ids),
        );

        return $this->json([
            'rows' => $listRepo->getTableRows($params, $config($withMissing)),
            'count' => $listRepo->getTableCount($params, $config($withMissing)),
            'total_count' => $listRepo->getTableUnfilteredCount($config()),
        ]);
    }

    /**
     * Search the tracker's cached anime list by title, English title or id (at most 20 results), with the season
     * folder of each result if it has one: {results: [{id, title, title_en, media_type, num_episodes, folder,
     * episode_offset}]}.
     */
    #[Route('/{tracker}/list-anime/search', name: 'tracker_list_anime_search', methods: ['GET'])]
    public function apiListAnimeSearch(
        string              $tracker,
        ListAnimeRepository $listRepo,
        #[MapQueryParameter]
        string              $q = '',
    ): Response
    {
        return $this->json(['results' => $listRepo->search($tracker, $q)]);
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
        $bus->dispatch(new RunCommandMessage("anime:cache-refresh anime --tracker $tracker"), [new TransportNamesStamp('core_async')]);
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
                'num_volumes_read' => 'e.numVolumesRead',
                'num_chapters_read' => 'e.numChaptersRead',
                'score' => 'e.score',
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
        $bus->dispatch(new RunCommandMessage("anime:cache-refresh manga --tracker $tracker"), [new TransportNamesStamp('core_async')]);
        return $this->json(['ok' => true]);
    }

    #[Route('/downloads/table', name: 'downloads_table', methods: ['GET'])]
    public function apiDownloadsTable(
        EpisodeDownloadRepository $episodeRepo,
        DownloadFileStatus        $fileStatus,
        #[MapQueryString]
        TableParameters           $params
    ): Response
    {
        // The latest first, also when the user clears the sorting
        if ($params->getSorterField() === null) {
            $params->setSorterField('id')->setSorterOrder('descend');
        }
        // The tracker names as values: MySQL refuses to compare the two columns when their tables have different
        // collations, which depends on when each database was created
        $sameTracker = implode(' OR ', array_map(
            static fn(string $tracker): string => "(dt.tracker = '$tracker' AND l.tracker = '$tracker')",
            [MyAnimeListTracker::TRACKER_NAME, AniListTracker::TRACKER_NAME],
        ));
        $config = new TableConfiguration(
            rootEntityClass: EpisodeDownload::class,
            rootAlias: 'e',
            fieldMappings: [
                'id' => 'e.id',
                'provider' => 'e.provider',
                'tracker' => 'dt.tracker',
                'tracker_id' => 'dt.trackerId',
                // Of the cached list: null when the anime is no longer in it
                'title' => 'l.title',
                'episode_url' => 'e.episodeUrl',
                'library' => 'e.library',
                'folder' => 'e.folder',
                'file' => 'e.file',
                'episode' => 'e.episode',
                'started' => 'e.started',
                'completed' => 'e.completed',
                'state' => 'e.state',
                'removed_at' => 'e.removedAt',
            ],
            joins: [
                'a' => 'e.attempts',
                'trackers' => 'e.trackers',
                TableJoin::left(
                    join: EpisodeDownloadTracker::class,
                    alias: 'dt',
                    condition: 'dt.episodeDownload = e AND dt.isTrigger = true'
                ),
                TableJoin::left(join: ListAnime::class, alias: 'l', condition: "l.id = dt.trackerId AND ($sameTracker)"),
            ],
            fetchJoins: ['a', 'trackers'],
            hydrateObjects: true,
            rowTransformer: function (array $row, EpisodeDownload $entity) use ($fileStatus): array {
                // Include last attempt details for easy error inspection in UI tables
                $lastAttempt = $entity->getLastAttempt();
                $row['last_error'] = $this->lastError($entity);
                $row['attempts_count'] = $entity->getAttempts()->count();
                // Automatic retry waiting for its time (the download stays in its error state meanwhile)
                $row['next_retry_at'] = $lastAttempt?->getState() === EpisodeDownloadState::created ? $lastAttempt->getScheduledAt() : null;
                $row['retry_index'] = $lastAttempt?->getRetryIndex() ?? 0;
                // Whether the file of a completed download is on disk (null for the other states)
                $row['file_status'] = $fileStatus->of($entity)?->value;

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
     * Scrape a page and queue its episodes (or only preview them, with "save": false). Answers {results, missing}: one
     * row per episode of the page (see resultPayload()), and the chosen "episode_urls" the page does not have. The
     * "Add download" drawer previews first, then saves the chosen episodes (see the README, "Add download"). It sends
     * "manual": true: without it the request is an automatic download, of the external program that listens to the
     * AnimeWorld socket: only the anime chosen in the Settings page are accepted, and an episode that an admin cancelled
     * or deleted is not queued again.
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
        } catch (CacheAnimeNotFoundException|AutomaticDownloadRefusedException|InvalidEpisodeNumberException $e) {
            throw AnimeUserFacingException::badRequest($e->getMessage(), $e);
        } catch (AnimeLibraryBusyException $e) {
            throw AnimeUserFacingException::conflict($e->getMessage(), $e);
        } catch (SiteUnavailableException|ProviderFetchException|ScrapeParsingException $e) {
            throw AnimeUserFacingException::badGateway('The provider page could not be read: ' . $e->getMessage(), $e);
        }

        // Chosen episodes the page does not have (any more): the preview they came from is out of date
        $missing = [];
        if ($downloadReq->getEpisodeUrls() !== null) {
            $found = array_map(static fn(EpisodeDownloadResult $r): ?string => $r->getEpisodeUrl(), $results);
            $missing = array_values(array_diff(array_unique($downloadReq->getEpisodeUrls()), $found));
        }

        return $this->json([
            'results' => array_map($this->resultPayload(...), $results),
            'missing' => $missing,
        ]);
    }

    /**
     * How many downloads are running right now, for the counter of the site menu (see the README, "Live downloads"):
     * {running}, the "downloading" downloads whose lock a process holds (an interrupted one does not count). null when
     * the library guard stays busy for 2 s: the page keeps the value it had. The page reads it again after every
     * "changed" event, so it never needs more than this.
     */
    #[Route('/downloads/live', name: 'downloads_live', methods: ['GET'])]
    public function apiDownloadsLive(
        EpisodeDownloadRepository $downloadRepository,
        AnimeLibraryGuard         $guard,
        EpisodeDownloadManager    $downloadManager,
    ): Response
    {
        $downloading = $downloadRepository->findBy(['state' => EpisodeDownloadState::downloading]);
        try {
            // Only probes the download locks: a pending season folder operation does not block it
            $running = $guard->runOrFail(
                static fn(): int => count(array_filter($downloading, $downloadManager->isRunning(...))),
                2.0,
                checkPending: false,
            );
        } catch (AnimeLibraryBusyException) {
            $running = null;
        }

        return $this->json(['running' => $running]);
    }

    /**
     * One download with its attempts. "running" tells whether a process holds the download lock (null when the
     * library guard is busy); a "downloading" download that is not running was interrupted. "file_status" tells
     * whether the file of a completed download is on disk (null for the other states).
     */
    #[Route('/downloads/{download}', name: 'downloads_id', requirements: ['download' => '\d+'], methods: ['GET'])]
    public function apiDownloadsId(
        #[MapEntity(message: "Download not found.")] EpisodeDownload $download,
        AnimeLibraryGuard                                            $guard,
        EpisodeDownloadManager                                       $downloadManager,
        DownloadFileStatus                                           $fileStatus,
    ): Response
    {
        $running = null;
        if ($download->getState() === EpisodeDownloadState::downloading) {
            try {
                $running = $guard->runOrFail(fn(): bool => $downloadManager->isRunning($download), 2.0, checkPending: false);
            } catch (AnimeLibraryBusyException) {
                $running = null;
            }
        }

        return $this->json([
            "download" => $download,
            "attempts" => $download->getAttempts()->toArray(),
            "running" => $running,
            "interrupted" => $running === false,
            "file_status" => $fileStatus->of($download)?->value,
        ]);
    }

    /**
     * Read-only library check: the series whose download records do not match the files on disk, with the reasons
     * and the proposals (see the "Library check" section of the bundle README). Runs synchronously.
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/library-check', name: 'library_check', methods: ['GET'])]
    public function apiLibraryCheck(AnimeLibraryChecker $checker): Response
    {
        return $this->json($checker->check()->toArray());
    }

    /**
     * Preview a Relink: the chosen file of each download, checked (see LibraryRelinker). Changes nothing.
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/library-check/relink/preview', name: 'library_check_relink_preview', methods: ['POST'])]
    public function apiLibraryCheckRelinkPreview(#[MapRequestPayload] LibraryRelinkInput $input, LibraryRelinker $relinker): Response
    {
        return $this->json($relinker->preview($input->rows)->toArray());
    }

    /**
     * Apply a previewed Relink (body with "fingerprint"): 409 with the new preview when it changed.
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/library-check/relink', name: 'library_check_relink', methods: ['POST'])]
    public function apiLibraryCheckRelink(#[MapRequestPayload] LibraryRelinkInput $input, LibraryRelinker $relinker): Response
    {
        if ($input->fingerprint === null) {
            throw AnimeUserFacingException::badRequest('Preview the relink first: the fingerprint of the preview is missing.');
        }

        return $this->libraryFix(fn(): array => $relinker->execute($input->rows, $input->fingerprint));
    }

    /**
     * Video files of a folder that no download uses, for the manual pick of a Relink.
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/library-check/unowned-files', name: 'library_check_unowned_files', methods: ['GET'])]
    public function apiLibraryCheckUnownedFiles(LibraryRelinker $relinker, #[MapQueryParameter] string $folder = '', #[MapQueryParameter] string $library = 'series'): Response
    {
        if (trim($folder) === '') {
            throw AnimeUserFacingException::badRequest('The folder is required.');
        }
        $chosen = Library::tryFrom($library) ?? throw AnimeUserFacingException::badRequest('The library must be "series" or "films".');

        return $this->json($relinker->unownedFiles($chosen, $folder));
    }

    /**
     * Preview a removed mark action ("mark", "unmark", "redownload") on some downloads (see LibraryRemovedMarks).
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/library-check/removed/preview', name: 'library_check_removed_preview', methods: ['POST'])]
    public function apiLibraryCheckRemovedPreview(#[MapRequestPayload] LibraryRemovedInput $input, LibraryRemovedMarks $marks): Response
    {
        return $this->json($marks->preview($input->action, $input->ids)->toArray());
    }

    /**
     * Apply a previewed removed mark action (body with "fingerprint"): 409 with the new preview when it changed.
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/library-check/removed', name: 'library_check_removed', methods: ['POST'])]
    public function apiLibraryCheckRemoved(#[MapRequestPayload] LibraryRemovedInput $input, LibraryRemovedMarks $marks): Response
    {
        if ($input->fingerprint === null) {
            throw AnimeUserFacingException::badRequest('Preview the action first: the fingerprint of the preview is missing.');
        }

        return $this->libraryFix(fn(): array => $marks->execute($input->action, $input->ids, $input->fingerprint));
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
     * Stop a download that is queued, waiting for an automatic retry or running: answers {outcome, message, download}; 409
     * when there is nothing to stop. The worker of a running one stops within a few seconds.
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/downloads/{download}/cancel', name: 'downloads_id_cancel', requirements: ['download' => '\d+'], methods: ['POST'])]
    public function apiDownloadsIdCancel(
        #[MapEntity(message: "Download not found.")] EpisodeDownload $download,
        EpisodeDownloadManager                                       $downloadManager
    ): Response
    {
        try {
            $result = $downloadManager->cancelDownload($download, wait: false);
        } catch (DownloadActionException|AnimeLibraryBusyException $e) {
            throw AnimeUserFacingException::conflict($e->getMessage(), $e);
        }

        return $this->json($this->resultPayload($result));
    }

    /**
     * Delete the record of a download that is not running, and its file when "delete_file" is true; 409 with the reason
     * when it cannot. A POST: some proxies drop the body of a DELETE.
     */
    #[IsGranted('ROLE_ADMIN_ANIME', null, 'Access Denied.')]
    #[Route('/downloads/{download}/delete', name: 'downloads_id_delete', requirements: ['download' => '\d+'], methods: ['POST'])]
    public function apiDownloadsIdDelete(
        #[MapEntity(message: "Download not found.")] EpisodeDownload $download,
        #[MapRequestPayload] DownloadDeleteInput                     $input,
        DownloadDeleter                                              $deleter
    ): Response
    {
        try {
            $deleter->delete($download, $input->deleteFile);
        } catch (DownloadActionException|AnimeLibraryBusyException $e) {
            throw AnimeUserFacingException::conflict($e->getMessage(), $e);
        }

        return $this->json(['ok' => true]);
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
     * @return array{episode_url: ?string, provider_episode: ?string, outcome: string, message: ?string, selectable: bool, default_selected: bool, no_season_folder: ?bool, retired: list<array{id: ?int, provider: ?string, episode: ?string}>, download: EpisodeDownload}
     */
    private function resultPayload(EpisodeDownloadResult $result): array
    {
        return [
            // The provider episode page and number (the key of a preview row): null for a retry or a provider switch
            'episode_url' => $result->getEpisodeUrl(),
            'provider_episode' => $result->getProviderEpisode(),
            'outcome' => $result->getOutcome()->value,
            'message' => $result->getMessage(),
            'selectable' => $result->getOutcome()->isSelectable(),
            'default_selected' => $result->getOutcome()->isSelectedByDefault(),
            'no_season_folder' => $result->hasNoSeasonFolder(),
            'retired' => array_map(static fn(EpisodeDownload $d): array => [
                'id' => $d->getId(),
                'provider' => $d->getProvider(),
                'episode' => $d->getEpisode() ?? $d->getOriginalEpisode(),
            ], $result->getRetired()),
            'download' => $result->getDownload(),
        ];
    }

    /**
     * Takes the "Missing" filter, which is no column, out of the parameters of a table: the ids of the anime with missing
     * episodes, or null when the table is not filtered by them.
     *
     * @param array<int, SeasonGapsReport> $reports by anime id
     * @return list<int>|null
     */
    private function takeMissingFilter(TableParameters $params, array $reports): ?array
    {
        $filters = $params->getFilters();
        $asked = $this->asksForMissing($filters['missing'] ?? null);
        unset($filters['missing']);
        $params->setFilters($filters);

        return $asked ? array_keys(array_filter($reports, static fn(SeasonGapsReport $report): bool => $report->holes() !== [])) : null;
    }

    /**
     * Limits a table to a tracker, and to these anime when they are given.
     *
     * @param list<int>|null $ids
     */
    private static function ofTracker(string $tracker, ?array $ids): \Closure
    {
        return static function (QueryBuilder $qb, string $alias) use ($tracker, $ids): void {
            $qb->andWhere("$alias.tracker = :fixedTracker")->setParameter('fixedTracker', $tracker);
            if ($ids !== null) {
                // No id is 0: an empty list matches nothing
                $qb->andWhere("$alias.id IN (:missingIds)")->setParameter('missingIds', $ids ?: [0]);
            }
        };
    }

    /**
     * Whether the "Missing" filter of a table asks for the anime with missing episodes: its only
     * option, "missing", in a rule {operator: "in", value: ["missing"]} (or a list of rules, as for the other filters).
     */
    private function asksForMissing(mixed $rules): bool
    {
        if (isset($rules['operator'])) {
            $rules = [$rules];
        }

        return is_array($rules) && array_any($rules, static fn(mixed $rule): bool => is_array($rule) && in_array('missing', (array) ($rule['value'] ?? []), true));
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

    private function createRequest(string $tracker, SeasonFolderInput $input, ?SeasonOneSuggestion $suggestion): ReorganizationRequest
    {
        if ($input->id === null) {
            throw AnimeUserFacingException::badRequest('The anime id is required.');
        }

        return new ReorganizationRequest(ReorganizationKind::create, $tracker, $input->id, $input->folder, $input->episodeOffset,
            $this->plexmatchTitle($input, $suggestion), $input->plexmatchReplace, Library::from($input->library), $input->parts);
    }

    private function editRequest(SeasonFolder $season, SeasonFolderInput $input, ?SeasonOneSuggestion $suggestion): ReorganizationRequest
    {
        return new ReorganizationRequest(ReorganizationKind::edit, $season->getTracker(), $season->getId(), $input->folder, $input->episodeOffset,
            $this->plexmatchTitle($input, $suggestion), $input->plexmatchReplace, Library::from($input->library), $input->parts);
    }

    /**
     * Season 1 of the series, for the ".plexmatch" title: looked up (network, outside the library guard, cached for a
     * day) when the ".plexmatch" is written. Previews always show it, so the user can pick another anime of the chain;
     * executions need it only when no title was typed.
     */
    private function seasonOne(SeasonOneResolver $resolver, string $tracker, ?int $id, SeasonFolderInput $input, bool $onlyWithoutTitle = false): ?SeasonOneSuggestion
    {
        // Films have no .plexmatch
        if (!$input->plexmatchWrite || $id === null || $input->folder === '' || $input->library === Library::films->value) {
            return null;
        }
        if ($onlyWithoutTitle && trim((string) $input->plexmatchTitle) !== '') {
            return null;
        }

        return $resolver->resolve($tracker, $id, '/' . trim($input->folder, '/'));
    }

    private function plexmatchTitle(SeasonFolderInput $input, ?SeasonOneSuggestion $suggestion): ?string
    {
        if (!$input->plexmatchWrite || $input->library === Library::films->value) {
            return null;
        }
        $typed = trim((string) $input->plexmatchTitle);

        return $typed !== '' ? $typed : $suggestion?->getTitle();
    }

    private function deleteRequest(SeasonFolder $season, SeasonFolderDeleteInput $input): ReorganizationRequest
    {
        return new ReorganizationRequest(
            $input->mode === 'temp' ? ReorganizationKind::delete_temp : ReorganizationKind::delete_keep,
            $season->getTracker(),
            $season->getId(),
        );
    }

    private function preview(SeasonFolderReorganizer $reorganizer, ReorganizationRequest $request, ?SeasonOneSuggestion $suggestion = null): Response
    {
        try {
            return $this->json([...$reorganizer->preview($request)->toArray(), 'season_one' => $suggestion?->toArray()]);
        } catch (AnimeLibraryBusyException $e) {
            throw AnimeUserFacingException::conflict($e->getMessage(), $e);
        }
    }

    /**
     * Execute a previewed operation. A changed preview or blocking errors answer 409 with the new preview, so the
     * page can show it at once.
     */
    private function execute(SeasonFolderReorganizer $reorganizer, ReorganizationRequest $request, ?string $fingerprint): Response
    {
        if ($fingerprint === null || $fingerprint === '') {
            throw AnimeUserFacingException::badRequest('Preview the operation first: the fingerprint of the preview is required.');
        }

        try {
            return $this->json($reorganizer->execute($request, $fingerprint)->toArray());
        } catch (ReorganizationConflictException $e) {
            return $this->json([
                'title' => 'Conflict',
                'status' => Response::HTTP_CONFLICT,
                'detail' => $e->getMessage(),
                'preview' => $e->getPlan()?->toArray(),
            ], Response::HTTP_CONFLICT);
        } catch (AnimeLibraryBusyException $e) {
            throw AnimeUserFacingException::conflict($e->getMessage(), $e);
        } catch (ReorganizationFailedException $e) {
            throw new AnimeUserFacingException($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR, $e);
        }
    }

    /**
     * Run a library fix: 409 with the new preview when it changed or cannot be applied, 409 when the library is busy.
     *
     * @param callable(): array<string, mixed> $fix
     */
    private function libraryFix(callable $fix): Response
    {
        try {
            return $this->json($fix());
        } catch (LibraryFixConflictException $e) {
            return $this->json([
                'title' => 'Conflict',
                'status' => Response::HTTP_CONFLICT,
                'detail' => $e->getMessage(),
                'preview' => $e->getPreview(),
            ], Response::HTTP_CONFLICT);
        } catch (AnimeLibraryBusyException $e) {
            throw AnimeUserFacingException::conflict($e->getMessage(), $e);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function operationPayload(?SeasonFolderOperation $operation): ?array
    {
        if ($operation === null) {
            return null;
        }

        return [
            'id' => $operation->getId(),
            'kind' => $operation->getKind()->value,
            'tracker' => $operation->getTracker(),
            'tracker_id' => $operation->getTrackerId(),
            'state' => $operation->getState()->value,
            'created' => $operation->getCreated(),
            'finished' => $operation->getFinished(),
            // Holds absolute library paths: only for the users who can act on it
            'error' => $this->isGranted('ROLE_ADMIN_ANIME') ? $operation->getError() : null,
            'files' => count($operation->getMoves()),
        ];
    }
}
