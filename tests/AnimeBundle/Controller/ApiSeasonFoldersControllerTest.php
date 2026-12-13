<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Exception\AnimeLibraryRecoveryNeededException;
use App\AnimeBundle\Exception\ReorganizationConflictException;
use App\AnimeBundle\Model\Reorganization\ReorganizationKind;
use App\AnimeBundle\Model\Reorganization\ReorganizationPlan;
use App\AnimeBundle\Model\Reorganization\ReorganizationRequest;
use App\AnimeBundle\Service\AnimeStorage;
use App\AnimeBundle\Model\Tracker\SeasonOneSuggestion;
use App\AnimeBundle\Service\Reorganization\SeasonFolderReorganizer;
use App\AnimeBundle\Service\Reorganization\SeasonFolderSuggester;
use App\AnimeBundle\Service\SeasonOneResolver;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Season folder creation routes through the whole stack: roles, validation, fingerprint and conflicts.
 */
class ApiSeasonFoldersControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private SeasonFolderReorganizer $reorganizer;
    private SeasonFolderSuggester $suggester;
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

        self::assertResponseStatusCodeSame(404);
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
