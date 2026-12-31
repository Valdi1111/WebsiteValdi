<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Controller\ApiController;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Model\Api\SeasonFolderInput;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Exception\AnimeLibraryRecoveryNeededException;
use App\AnimeBundle\Exception\ReorganizationConflictException;
use App\AnimeBundle\Exception\UnsupportedWebsiteException;
use App\AnimeBundle\Model\Reorganization\ReorganizationKind;
use App\AnimeBundle\Model\Reorganization\ReorganizationPlan;
use App\AnimeBundle\Model\Reorganization\ReorganizationRequest;
use App\AnimeBundle\Model\SeasonGaps\MissingEpisodes;
use App\AnimeBundle\Model\SeasonGaps\MissingReason;
use App\AnimeBundle\Model\SeasonGaps\SeasonGapsReport;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\AnimeStorage;
use App\AnimeBundle\Model\Tracker\SeasonOneSuggestion;
use App\AnimeBundle\Service\MissingEpisodesFinder;
use App\AnimeBundle\Service\Reorganization\SeasonFolderReorganizer;
use App\AnimeBundle\Service\Reorganization\SeasonFolderSuggester;
use App\AnimeBundle\Service\SeasonGaps;
use App\AnimeBundle\Service\SeasonOneResolver;
use App\CoreBundle\Model\StandardTable\TableConfiguration;
use App\CoreBundle\Model\StandardTable\TableParameters;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Season folder routes through the whole stack: creation (roles, validation, fingerprint and conflicts), and the missing
 * episodes in the table and on the provider page.
 */
class ApiSeasonFoldersControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private SeasonFolderReorganizer $reorganizer;
    private SeasonFolderSuggester $suggester;
    private MissingEpisodesFinder $finder;
    /** @var list<ReorganizationRequest> */
    private array $requests = [];

    public function testPreviewAnswersThePlan(): void
    {
        $client = $this->client();
        $this->reorganizer->method('preview')->willReturnCallback(function (ReorganizationRequest $request): ReorganizationPlan {
            $this->requests[] = $request;
            return $this->plan($request);
        });

        $this->post($client, '/api/myanimelist/season-folders/preview', ['id' => 61987, 'folder' => '/Kusuriya/Stagione 3', 'episode_offset' => 12]);

        self::assertResponseIsSuccessful();
        self::assertSame('abc', self::jsonResponse($client)['fingerprint']);
        self::assertSame(ReorganizationKind::create, $this->requests[0]->getKind());
        self::assertSame(12, $this->requests[0]->getOffset());
        // The .plexmatch title is the suggested season 1, shown with the preview
        self::assertSame('Made in Abyss', $this->requests[0]->getPlexmatchTitle());
        self::assertSame('Made in Abyss', self::jsonResponse($client)['season_one']['title']);
    }

    public function testTypedPlexmatchTitleWinsAndCanBeTurnedOff(): void
    {
        $client = $this->client();
        $this->reorganizer->method('preview')->willReturnCallback(function (ReorganizationRequest $request): ReorganizationPlan {
            $this->requests[] = $request;
            return $this->plan($request);
        });

        $this->post($client, '/api/myanimelist/season-folders/preview', ['id' => 1, 'folder' => '/Show/Stagione 2', 'episode_offset' => 0, 'plexmatch_title' => 'My Show']);
        $this->post($client, '/api/myanimelist/season-folders/preview', ['id' => 1, 'folder' => '/Show/Stagione 2', 'episode_offset' => 0, 'plexmatch_write' => false]);

        self::assertSame('My Show', $this->requests[0]->getPlexmatchTitle());
        self::assertNull($this->requests[1]->getPlexmatchTitle());
    }

    public function testAFilmIsAskedInTheFilmsLibraryWithoutPlexmatch(): void
    {
        $client = $this->client();
        $this->reorganizer->method('preview')->willReturnCallback(function (ReorganizationRequest $request): ReorganizationPlan {
            $this->requests[] = $request;
            return $this->plan($request);
        });

        $this->post($client, '/api/myanimelist/season-folders/preview', ['id' => 1, 'library' => 'films', 'folder' => '/Suzume (2022)', 'episode_offset' => 0]);

        self::assertResponseIsSuccessful();
        self::assertSame(Library::films, $this->requests[0]->getLibrary());
        self::assertNull($this->requests[0]->getPlexmatchTitle(), 'films have no .plexmatch');
        self::assertNull(self::jsonResponse($client)['season_one']);

        // Only the two libraries exist; without a library the series one is meant
        $this->post($client, '/api/myanimelist/season-folders/preview', ['id' => 1, 'library' => 'music', 'folder' => '/X', 'episode_offset' => 0]);
        self::assertResponseStatusCodeSame(422);
        $this->post($client, '/api/myanimelist/season-folders/preview', ['id' => 1, 'folder' => '/Show/Stagione 1', 'episode_offset' => 0]);
        self::assertSame(Library::series, $this->requests[1]->getLibrary());
    }

    public function testAnEditSaysWhichFilesWithoutRecordMoveWithTheSeason(): void
    {
        $client = $this->client();
        $this->reorganizer->method('preview')->willReturnCallback(function (ReorganizationRequest $request): ReorganizationPlan {
            $this->requests[] = $request;
            return $this->plan($request);
        });
        $season = new SeasonFolder()->setId(1)->setTracker('myanimelist')->setFolder('/Show/Stagione 1')->setEpisodeOffset(0);

        // Called directly: #[MapEntity] would need the database
        foreach ([null, [], ['Show_Ep_01.mp4']] as $names) {
            static::getContainer()->get(ApiController::class)->apiSeasonFoldersIdPreview(
                $season, new SeasonFolderInput(folder: '/Show/Stagione 2', unownedFiles: $names), $this->reorganizer, static::getContainer()->get(SeasonOneResolver::class),
            );
        }
        self::assertSame([null, [], ['Show_Ep_01.mp4']], array_map(static fn(ReorganizationRequest $request): ?array => $request->getUnownedFiles(), $this->requests));

        $this->post($client, '/api/myanimelist/season-folders/preview', ['id' => 1, 'folder' => '/Show/Stagione 2', 'episode_offset' => 0, 'unowned_files' => ['Show_Ep_01.mp4']]);
        self::assertResponseIsSuccessful();
        $this->post($client, '/api/myanimelist/season-folders/preview', ['id' => 1, 'folder' => '/Show/Stagione 2', 'episode_offset' => 0, 'unowned_files' => [['name' => 'Show_Ep_01.mp4']]]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testTheFilmsFileManagerExistsOnlyWithAFilmsLibrary(): void
    {
        // The file manager routes also need ROLE_USER, which every logged-in user has
        $client = $this->client(['ROLE_USER', 'ROLE_USER_ANIME']);

        $client->request('GET', self::url('anime.domain_name', '/api/film-files/folders'), ['id' => '/']);

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheFilmsFileManagerNeverCreatesAMissingFilmsLibrary(): void
    {
        $client = $this->client(['ROLE_USER', 'ROLE_USER_ANIME']);
        // Configured, but its folder is missing (an unmounted disk)
        $missing = sys_get_temp_dir() . '/anime-api-test-' . bin2hex(random_bytes(4));
        static::getContainer()->set(LibraryRoots::class, new LibraryRoots(sys_get_temp_dir(), $missing . '/Anime Film'));

        $client->request('GET', self::url('anime.domain_name', '/api/film-files/folders'), ['id' => '/']);

        self::assertResponseStatusCodeSame(503);
        // Through HTTP: the message reaches the page
        self::assertStringContainsString('is its disk mounted?', self::jsonResponse($client)['detail']);
        self::assertDirectoryDoesNotExist($missing);
    }

    public function testPlexmatchTitleIsOneLine(): void
    {
        $client = $this->client();

        $this->post($client, '/api/myanimelist/season-folders/preview', ['id' => 1, 'folder' => '/Show/Stagione 2', 'episode_offset' => 0, 'plexmatch_title' => "Show\ntvdbid: 1"]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testExecutionNeedsTheFingerprint(): void
    {
        $client = $this->client();

        $this->post($client, '/api/myanimelist/season-folders', ['id' => 61987, 'folder' => '/Kusuriya/Stagione 3', 'episode_offset' => 12]);

        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('Preview the operation first', self::jsonResponse($client)['detail']);
    }

    public function testChangedPreviewAnswersTheNewOne(): void
    {
        $client = $this->client();
        $this->reorganizer->method('execute')->willReturnCallback(fn(ReorganizationRequest $request) => throw new ReorganizationConflictException(
            'The library changed since the preview: check the new preview and apply again.',
            $this->plan($request, 'def'),
        ));

        $this->post($client, '/api/myanimelist/season-folders', ['id' => 61987, 'folder' => '/Kusuriya/Stagione 3', 'episode_offset' => 12, 'fingerprint' => 'abc']);

        self::assertResponseStatusCodeSame(409);
        $json = self::jsonResponse($client);
        self::assertStringContainsString('changed since the preview', $json['detail']);
        self::assertSame('def', $json['preview']['fingerprint']);
    }

    public function testPendingOperationBlocks(): void
    {
        $client = $this->client();
        $this->reorganizer->method('preview')->willThrowException(new AnimeLibraryRecoveryNeededException(7));

        $this->post($client, '/api/myanimelist/season-folders/preview', ['id' => 61987, 'folder' => '/Kusuriya/Stagione 3', 'episode_offset' => 0]);

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('operation #7 was interrupted', self::jsonResponse($client)['detail']);
    }

    public function testFolderCannotClimbOutOfTheLibrary(): void
    {
        $client = $this->client();

        $this->post($client, '/api/myanimelist/season-folders/preview', ['id' => 61987, 'folder' => '/Show/../../etc', 'episode_offset' => 0]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testOnlyAdminsChangeSeasonFolders(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);

        $this->post($client, '/api/myanimelist/season-folders/preview', ['id' => 61987, 'folder' => '/Kusuriya/Stagione 3', 'episode_offset' => 0]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testSuggestionsAnswerWhatTheSuggesterGives(): void
    {
        $client = $this->client();
        $payload = [
            'first_episode' => '1',
            'provider_name' => 'DrStoneScienceFuture',
            'series_folders' => [['folder' => '/DrStone', 'source' => 'related', 'exists' => true, 'anime' => ['id' => 2002, 'title' => 'Dr. Stone']]],
            'suggestions' => [['kind' => 'continue', 'folder' => '/DrStone/Stagione 3', 'season' => 3, 'offset' => 22, 'after_episode' => '22', 'confirm' => null, 'series_source' => 'related']],
            'tracker_error' => null,
            'unreachable' => null,
        ];
        $calls = [];
        $this->suggester->method('suggest')->willReturnCallback(function (string $tracker, int $id) use ($payload, &$calls): array {
            $calls[] = [$tracker, $id];
            return $payload;
        });

        $client->request('GET', self::url('anime.domain_name', '/api/myanimelist/anime/3000/season-folder-suggestions'));

        self::assertResponseIsSuccessful();
        self::assertSame($payload, self::jsonResponse($client));
        self::assertSame([['myanimelist', 3000]], $calls);
    }

    public function testSuggestionsAreForAdminsOnly(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);

        $client->request('GET', self::url('anime.domain_name', '/api/myanimelist/anime/3000/season-folder-suggestions'));

        self::assertResponseStatusCodeSame(403);
    }

    public function testSuggestionsOfAnUnknownTrackerAreNotFound(): void
    {
        $client = $this->client();

        $client->request('GET', self::url('anime.domain_name', '/api/nope/anime/3000/season-folder-suggestions'));

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheTableHasTheMissingEpisodesOfEachFolder(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);
        $calls = $this->tableWithGaps();

        $client->request('GET', self::url('anime.domain_name', '/api/myanimelist/season-folders/table'));

        self::assertResponseIsSuccessful();
        $json = self::jsonResponse($client);
        self::assertSame([
            ['id' => 1, 'missing' => ['count' => 7, 'episodes' => '8, 11-16', 'own' => 7, 'disk_read' => false]],
            ['id' => 2, 'missing' => ['count' => 0, 'episodes' => '', 'own' => 0, 'disk_read' => false]],
            // A film, and a season folder added after the gaps were read
            ['id' => 3, 'missing' => null],
            ['id' => 4, 'missing' => null],
        ], $json['rows']);
        self::assertSame(['rows' => null, 'count' => null, 'total_count' => null], $calls->getArrayCopy());
    }

    public function testTheMissingFilterBecomesTheIdsOfTheFoldersWithHoles(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);
        $calls = $this->tableWithGaps();

        $client->request('GET', self::url('anime.domain_name', '/api/myanimelist/season-folders/table'), [
            'filters' => ['missing' => [['operator' => 'in', 'value' => ['missing']]], 'folder' => [['operator' => 'like', 'value' => 'Show']]],
        ]);

        self::assertResponseIsSuccessful();
        // The total stays the one of the tracker
        self::assertSame(['rows' => [1], 'count' => [1], 'total_count' => null], $calls->getArrayCopy());

        // One rule instead of a list, as the other filters accept; and another value filters nothing
        $client->request('GET', self::url('anime.domain_name', '/api/myanimelist/season-folders/table'), ['filters' => ['missing' => ['operator' => 'in', 'value' => ['missing']]]]);
        self::assertSame([1], $calls['rows']);
        $client->request('GET', self::url('anime.domain_name', '/api/myanimelist/season-folders/table'), ['filters' => ['missing' => [['operator' => 'in', 'value' => ['other']]]]]);
        self::assertNull($calls['rows']);
    }

    public function testNoFolderWithHolesGivesAnEmptyTable(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);
        $calls = $this->tableWithGaps([2 => new SeasonGapsReport(first: 1, last: 12)]);

        $client->request('GET', self::url('anime.domain_name', '/api/myanimelist/season-folders/table'), ['filters' => ['missing' => [['operator' => 'in', 'value' => ['missing']]]]]);

        self::assertResponseIsSuccessful();
        self::assertSame([0], $calls['rows'], 'no anime has id 0');
    }

    public function testTheMissingEpisodesAreLookedForOnTheProviderPage(): void
    {
        $client = $this->client();
        $calls = [];
        $this->finder->method('find')->willReturnCallback(function (string $tracker, int $id, ?string $url) use (&$calls): ?array {
            $calls[] = [$tracker, $id, $url];

            return $id === 1 ? ['status' => 'ready', 'episodes' => [['episode_url' => '/play/show.abc/ep8', 'provider_episode' => '8', 'episodes' => '8']]] : null;
        });

        $this->post($client, '/api/myanimelist/anime/1/missing-episodes', ['url' => null]);
        self::assertResponseIsSuccessful();
        self::assertSame('/play/show.abc/ep8', self::jsonResponse($client)['episodes'][0]['episode_url']);

        $this->post($client, '/api/myanimelist/anime/1/missing-episodes', ['url' => 'https://www.animeworld.ac/play/show.abc/ep1']);
        self::assertResponseIsSuccessful();
        $this->post($client, '/api/myanimelist/anime/2/missing-episodes', []);
        self::assertResponseStatusCodeSame(404);

        self::assertSame([['myanimelist', 1, null], ['myanimelist', 1, 'https://www.animeworld.ac/play/show.abc/ep1'], ['myanimelist', 2, null]], $calls);
    }

    public function testTheOtherRequestsOfTheUserDoNotWaitForTheProviderPage(): void
    {
        $client = $this->client();
        $locked = null;
        $this->finder->method('find')->willReturnCallback(static function () use (&$locked): array {
            $locked = static::getContainer()->get('request_stack')->getSession()->isStarted();

            return ['status' => 'nothing_missing'];
        });

        $this->post($client, '/api/myanimelist/anime/1/missing-episodes', ['url' => null]);

        self::assertFalse($locked, 'the session is saved before the page is read');
    }

    public function testThePageUrlIsValidated(): void
    {
        $client = $this->client();
        $this->finder->method('find')->willThrowException(new UnsupportedWebsiteException());

        $this->post($client, '/api/myanimelist/anime/1/missing-episodes', ['url' => 'not a url']);
        self::assertResponseStatusCodeSame(422);
        $this->post($client, '/api/myanimelist/anime/1/missing-episodes', ['url' => '']);
        self::assertResponseStatusCodeSame(422);
        // A URL, but of no provider
        $this->post($client, '/api/myanimelist/anime/1/missing-episodes', ['url' => 'https://example.com/play/show']);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('No service has been found for the given url.', self::jsonResponse($client)['detail']);
    }

    public function testOnlyAdminsLookForMissingEpisodes(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);

        $this->post($client, '/api/myanimelist/anime/1/missing-episodes', ['url' => null]);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * Season folders 1 to 4 in the table, with these gaps, by id (default: 1 has holes, 2 has none, 3 is a film).
     *
     * @param array<int, SeasonGapsReport>|null $reports
     * @return \ArrayObject<string, ?list<int>> the ids each query of the table is limited to (null: no limit)
     */
    private function tableWithGaps(?array $reports = null): \ArrayObject
    {
        $gaps = $this->createStub(SeasonGaps::class);
        $gaps->method('forTracker')->willReturn($reports ?? [
            1 => new SeasonGapsReport(first: 1, last: 20, rows: [
                new MissingEpisodes([8], MissingReason::failed, 1, 71),
                new MissingEpisodes([9], MissingReason::removed, 1, 72),
                new MissingEpisodes([11, 12, 13, 14, 15, 16], MissingReason::never_downloaded, 1),
            ]),
            2 => new SeasonGapsReport(first: 1, last: 12),
            3 => new SeasonGapsReport(SeasonGapsReport::SKIPPED_FILM),
        ]);
        static::getContainer()->set(SeasonGaps::class, $gaps);

        $calls = new \ArrayObject();
        $limit = function (TableConfiguration $config): ?array {
            $qb = new QueryBuilder($this->createStub(EntityManagerInterface::class));
            ($config->getQueryModifier())($qb, 'e');
            self::assertSame('myanimelist', $qb->getParameter('fixedTracker')?->getValue());

            return $qb->getParameter('missingIds')?->getValue();
        };
        $repository = $this->createStub(SeasonFolderRepository::class);
        $repository->method('getTableRows')->willReturnCallback(function (TableParameters $params, TableConfiguration $config) use ($calls, $limit): array {
            self::assertArrayNotHasKey('missing', $params->getFilters(), 'not a column of the query');
            $calls['rows'] = $limit($config);

            return array_map(static fn(int $id): array => ($config->getRowTransformer())(['id' => $id], null), [1, 2, 3, 4]);
        });
        $repository->method('getTableCount')->willReturnCallback(function (TableParameters $params, TableConfiguration $config) use ($calls, $limit): int {
            $calls['count'] = $limit($config);

            return 4;
        });
        $repository->method('getTableUnfilteredCount')->willReturnCallback(function (TableConfiguration $config) use ($calls, $limit): int {
            $calls['total_count'] = $limit($config);

            return 4;
        });
        static::getContainer()->set(SeasonFolderRepository::class, $repository);

        return $calls;
    }

    /**
     * @param list<string> $roles
     */
    private function client(array $roles = ['ROLE_USER_ANIME', 'ROLE_ADMIN_ANIME']): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $this->reorganizer = $this->createStub(SeasonFolderReorganizer::class);
        static::getContainer()->set(SeasonFolderReorganizer::class, $this->reorganizer);
        $this->suggester = $this->createStub(SeasonFolderSuggester::class);
        static::getContainer()->set(SeasonFolderSuggester::class, $this->suggester);
        $this->finder = $this->createStub(MissingEpisodesFinder::class);
        static::getContainer()->set(MissingEpisodesFinder::class, $this->finder);
        // Season 1 of every anime: Made in Abyss (no tracker call)
        $seasonOne = $this->createStub(SeasonOneResolver::class);
        $seasonOne->method('resolve')->willReturn(new SeasonOneSuggestion('myanimelist', [], 34599, 'Made in Abyss', SeasonOneSuggestion::SOURCE_CHAIN));
        static::getContainer()->set(SeasonOneResolver::class, $seasonOne);
        // The test environment has no library folder
        static::getContainer()->set(AnimeStorage::class, new AnimeStorage(new LibraryRoots(sys_get_temp_dir() . '/anime-api-test')));
        $this->logIn($client, $this->createUser($roles));

        return $client;
    }

    private function post(KernelBrowser $client, string $path, array $body): void
    {
        $client->request('POST', self::url('anime.domain_name', $path), server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body));
    }

    private function plan(ReorganizationRequest $request, string $fingerprint = 'abc'): ReorganizationPlan
    {
        return new ReorganizationPlan($request, null, [], [], [], $fingerprint);
    }
}
