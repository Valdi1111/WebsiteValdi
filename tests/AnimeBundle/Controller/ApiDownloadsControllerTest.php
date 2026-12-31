<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Service\AnimeLibraryGuard;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Exception\AnimeLibraryBusyException;
use App\AnimeBundle\Exception\AutomaticDownloadRefusedException;
use App\AnimeBundle\Exception\DownloadActionException;
use App\AnimeBundle\Exception\InvalidEpisodeNumberException;
use App\AnimeBundle\Exception\SiteUnavailableException;
use App\AnimeBundle\Model\EpisodeDownloadOutcome;
use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Model\EpisodeDownloadResult;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\ListAnimeStatus;
use App\AnimeBundle\Model\ScrapedEpisode;
use App\AnimeBundle\Service\AnimeStorage;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use App\AnimeBundle\Service\Library\DownloadDeleter;
use App\CoreBundle\Model\StandardTable\TableConfiguration;
use App\CoreBundle\Model\StandardTable\TableParameters;
use App\CoreBundle\Model\StandardTable\TableRepositoryTrait;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Doctrine\ORM\Query\AST\SelectStatement;
use Doctrine\ORM\Query\Parser;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Download API through the whole stack: the {results, missing} payload of "Add download" and its choice of episodes,
 * the title of the downloads table, and the user-facing status and message of each error.
 */
class ApiDownloadsControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private EpisodeDownloadManager $manager;

    public function testAddAnswersOneRowPerEpisode(): void
    {
        $client = $this->client();
        $download = new EpisodeDownload()->setProvider('animeworld')->setEpisodeUrl('/play/show.abc/3')->setEpisode('3')
            ->setFile('Show_Ep_03_SUB_ITA.mp4')->setState(EpisodeDownloadState::rejected_provider);
        $this->manager->method('processDownloadRequest')->willReturn([
            new EpisodeDownloadResult(EpisodeDownloadOutcome::rejected_provider, $download, 'The series follows animeunity.'),
        ]);

        $this->add($client);

        self::assertResponseIsSuccessful();
        $json = self::jsonResponse($client);
        self::assertSame([], $json['missing']);
        $row = $json['results'][0];
        self::assertSame('rejected_provider', $row['outcome']);
        self::assertSame('The series follows animeunity.', $row['message']);
        self::assertSame('rejected_provider', $row['download']['state']);
        self::assertSame('Show_Ep_03_SUB_ITA.mp4', $row['download']['file']);
        // A refusal can be chosen (it records the refusal) but does not start chosen
        self::assertTrue($row['selectable']);
        self::assertFalse($row['default_selected']);
    }

    public function testARowSaysItsPageEpisodeWhatItRetiredAndWhetherItGoesToTemp(): void
    {
        $client = $this->client();
        $new = new EpisodeDownload()->setProvider('animeunity')->setEpisodeUrl('/anime/1-show/10')->setEpisode('3')->setState(EpisodeDownloadState::created);
        $old = new EpisodeDownload()->setProvider('animeworld')->setEpisodeUrl('/play/show.abc/3')->setEpisode('3')->setState(EpisodeDownloadState::rejected_provider);
        $page = new ScrapedEpisode()->setProvider('animeunity')->setEpisodeUrl('/anime/1-show/10')->setEpisodeNumber('3');
        $this->manager->method('processDownloadRequest')->willReturn([
            new EpisodeDownloadResult(EpisodeDownloadOutcome::created, $new)->withEpisode($page, [$old], true),
        ]);

        $this->add($client);

        $row = self::jsonResponse($client)['results'][0];
        self::assertSame('/anime/1-show/10', $row['episode_url']);
        self::assertSame('3', $row['provider_episode']);
        self::assertTrue($row['selectable']);
        self::assertTrue($row['default_selected']);
        self::assertTrue($row['no_season_folder']);
        self::assertSame([['id' => null, 'provider' => 'animeworld', 'episode' => '3']], $row['retired']);
    }

    public function testChosenEpisodesThePageDoesNotHaveAreMissing(): void
    {
        $client = $this->client();
        $received = null;
        $page = new ScrapedEpisode()->setProvider('animeworld')->setEpisodeUrl('/play/show.abc/3')->setEpisodeNumber('3');
        $download = new EpisodeDownload()->setProvider('animeworld')->setEpisodeUrl('/play/show.abc/3')->setEpisode('3');
        $this->manager->method('processDownloadRequest')->willReturnCallback(function (EpisodeDownloadRequest $request) use (&$received, $page, $download): array {
            $received = $request;

            return [new EpisodeDownloadResult(EpisodeDownloadOutcome::created, $download)->withEpisode($page, [], false)];
        });

        $this->add($client, ['episode_urls' => ['/play/show.abc/3', '/play/show.abc/4'], 'save' => false]);

        self::assertResponseIsSuccessful();
        self::assertSame(['/play/show.abc/3', '/play/show.abc/4'], $received->getEpisodeUrls());
        self::assertFalse($received->isSave());
        self::assertSame(['/play/show.abc/4'], self::jsonResponse($client)['missing']);
    }

    public function testOnlyARequestThatSaysSoIsManual(): void
    {
        $client = $this->client();
        $manual = [];
        $this->manager->method('processDownloadRequest')->willReturnCallback(static function (EpisodeDownloadRequest $request) use (&$manual): array {
            $manual[] = $request->isManual();

            return [];
        });

        // The external program that listens to the AnimeWorld socket sends only the page
        $this->add($client);
        $this->add($client, ['manual' => true]);

        self::assertSame([false, true], $manual);
    }

    public function testTheOtherRequestsOfTheUserDoNotWaitForThePage(): void
    {
        $client = $this->client();
        $locked = null;
        $this->manager->method('processDownloadRequest')->willReturnCallback(static function () use (&$locked): array {
            $locked = static::getContainer()->get('request_stack')->getSession()->isStarted();

            return [];
        });

        $this->add($client);

        self::assertFalse($locked, 'the session is saved before the page is read');
    }

    public function testAnEmptyChoiceOfEpisodesIsRefused(): void
    {
        $client = $this->client();

        $this->add($client, ['episode_urls' => []]);
        self::assertResponseStatusCodeSame(422);

        $this->add($client, ['episode_urls' => ['']]);
        self::assertResponseStatusCodeSame(422);

        $this->add($client, ['episode_urls' => array_map(static fn(int $i): string => "/play/show.abc/$i", range(1, 501))]);
        self::assertResponseStatusCodeSame(422);

        $this->add($client, ['episode_urls' => [5]]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testTheUrlIsRequired(): void
    {
        $client = $this->client();

        $client->request('POST', self::url('anime.domain_name', '/api/downloads'), server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['episode_urls' => ['/play/show.abc/3']]));

        self::assertResponseStatusCodeSame(422);
    }

    public function testAnEpisodeChosenTwiceIsMissingOnce(): void
    {
        $client = $this->client();
        $this->manager->method('processDownloadRequest')->willReturn([]);

        $this->add($client, ['episode_urls' => ['/play/show.abc/4', '/play/show.abc/4']]);

        self::assertSame(['/play/show.abc/4'], self::jsonResponse($client)['missing']);
    }

    public function testOnlyAdminsAddDownloads(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);

        $this->add($client);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return iterable<string, array{0: \Throwable, 1: int, 2: string}>
     */
    public static function errorProvider(): iterable
    {
        yield 'library busy' => [new AnimeLibraryBusyException(), 409, 'Another operation on the anime library is running'];
        yield 'negative episode' => [new InvalidEpisodeNumberException('5', -12), 400, 'would have a negative number'];
        yield 'status not chosen' => [AutomaticDownloadRefusedException::status('myanimelist', ListAnimeStatus::dropped), 400, 'has the status "dropped"'];
        yield 'provider down' => [new SiteUnavailableException('[animeworld] Site is currently unavailable (HTTP 503)'), 502, 'The provider page could not be read'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('errorProvider')]
    public function testErrorsKeepTheirMessage(\Throwable $error, int $status, string $message): void
    {
        $client = $this->client();
        $this->manager->method('processDownloadRequest')->willThrowException($error);

        $this->add($client);

        self::assertResponseStatusCodeSame($status);
        self::assertStringContainsString($message, self::jsonResponse($client)['detail']);
    }

    public function testLiveCountsTheRunningDownloadsForEveryReader(): void
    {
        // A "downloading" download whose lock nobody holds was interrupted: it does not count
        $client = $this->client(['ROLE_USER_ANIME']);
        $running = new EpisodeDownload();
        $interrupted = new EpisodeDownload();
        $downloads = $this->createStub(EpisodeDownloadRepository::class);
        $downloads->method('findBy')->willReturn([$running, $interrupted]);
        static::getContainer()->set(EpisodeDownloadRepository::class, $downloads);
        $this->manager->method('isRunning')->willReturnCallback(static fn(EpisodeDownload $d): bool => $d === $running);

        $client->request('GET', self::url('anime.domain_name', '/api/downloads/live'));

        self::assertResponseIsSuccessful();
        self::assertSame(['running' => 1], self::jsonResponse($client));
    }

    public function testLiveIsUnknownWhileTheLibraryIsBusy(): void
    {
        // The page keeps the count it had
        $client = $this->client(['ROLE_USER_ANIME']);
        $downloads = $this->createStub(EpisodeDownloadRepository::class);
        $downloads->method('findBy')->willReturn([new EpisodeDownload()]);
        static::getContainer()->set(EpisodeDownloadRepository::class, $downloads);
        $guard = $this->createStub(AnimeLibraryGuard::class);
        $guard->method('runOrFail')->willThrowException(new AnimeLibraryBusyException());
        static::getContainer()->set(AnimeLibraryGuard::class, $guard);

        $client->request('GET', self::url('anime.domain_name', '/api/downloads/live'));

        self::assertResponseIsSuccessful();
        self::assertSame(['running' => null], self::jsonResponse($client));
    }

    public function testCancelAnswersTheOutcomeAndTheReasonOfARefusal(): void
    {
        $client = $this->client();
        $this->storedDownload();
        $this->manager->method('cancelDownload')->willReturnOnConsecutiveCalls(
            new EpisodeDownloadResult(EpisodeDownloadOutcome::cancelled, new EpisodeDownload()->setState(EpisodeDownloadState::cancelled)),
            $this->throwException(new DownloadActionException('There is nothing to cancel.')),
        );

        $this->post($client, '/api/downloads/5/cancel');
        self::assertResponseIsSuccessful();
        self::assertSame('cancelled', self::jsonResponse($client)['outcome']);
        self::assertSame('cancelled', self::jsonResponse($client)['download']['state']);

        $this->post($client, '/api/downloads/5/cancel');
        self::assertResponseStatusCodeSame(409);
        self::assertSame('There is nothing to cancel.', self::jsonResponse($client)['detail']);
    }

    public function testDeleteKeepsTheFileUnlessAsked(): void
    {
        $client = $this->client();
        $download = $this->storedDownload();
        $calls = [];
        $deleter = $this->createStub(DownloadDeleter::class);
        $deleter->method('delete')->willReturnCallback(static function (EpisodeDownload $deleted, bool $deleteFile) use (&$calls, $download): void {
            $calls[] = $deleteFile;
            self::assertSame($download, $deleted);
            if (count($calls) === 3) {
                throw new AnimeLibraryBusyException();
            }
        });
        static::getContainer()->set(DownloadDeleter::class, $deleter);

        $this->post($client, '/api/downloads/5/delete', []);
        self::assertResponseIsSuccessful();
        $this->post($client, '/api/downloads/5/delete', ['delete_file' => true]);
        self::assertResponseIsSuccessful();
        self::assertSame([false, true], $calls);

        $this->post($client, '/api/downloads/5/delete', []);
        self::assertResponseStatusCodeSame(409);
    }

    #[TestWith(['cancel'])]
    #[TestWith(['delete'])]
    public function testOnlyAdminsCancelAndDelete(string $action): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);
        $this->storedDownload();

        $this->post($client, "/api/downloads/5/$action", []);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * The table joins the cached list of the trigger tracker, filters on its title, and shows the latest downloads first.
     */
    public function testTheTableReadsTheTitleFromTheListOfTheTriggerTracker(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);
        $asked = null;
        $downloads = $this->createStub(EpisodeDownloadRepository::class);
        $downloads->method('getTableRows')->willReturnCallback(static function (TableParameters $params, TableConfiguration $config) use (&$asked): array {
            $asked = [$params, $config];

            return [];
        });
        static::getContainer()->set(EpisodeDownloadRepository::class, $downloads);

        $client->request('GET', self::url('anime.domain_name', '/api/downloads/table?filters[title][0][operator]=like&filters[title][0][value]=frieren'));

        self::assertResponseIsSuccessful();
        [$params, $config] = $asked;
        self::assertSame(['id', 'descend'], [$params->getSorterField(), $params->getSorterOrder()]);

        // The joins and the filter of the table, in a query that Doctrine reads with the real mappings
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $query = $entityManager->createQueryBuilder()->select('e')->from(EpisodeDownload::class, 'e');
        $table = new class {
            use TableRepositoryTrait {
                applyConfiguredJoins as public;
                applyConfiguredFilters as public;
            }
        };
        $table->applyConfiguredJoins($query, $config);
        $table->applyConfiguredFilters($query, $params, $config);
        $dql = $query->getDQL();
        self::assertStringContainsString('LOWER(l.title) LIKE', $dql);
        // Never one tracker column against the other: the collations of the two tables may differ
        self::assertStringContainsString("l.id = dt.trackerId AND ((dt.tracker = 'myanimelist' AND l.tracker = 'myanimelist') OR (dt.tracker = 'anilist' AND l.tracker = 'anilist'))", $dql);
        self::assertInstanceOf(SelectStatement::class, new Parser($entityManager->createQuery($dql))->getAST());
    }

    /**
     * The download every id of a URL finds
     */
    private function storedDownload(): EpisodeDownload
    {
        $download = new EpisodeDownload()->setState(EpisodeDownloadState::created);
        $downloads = $this->createStub(EpisodeDownloadRepository::class);
        $downloads->method('find')->willReturn($download);
        static::getContainer()->set(EpisodeDownloadRepository::class, $downloads);

        return $download;
    }

    private function post(KernelBrowser $client, string $path, array $body = []): void
    {
        $client->request('POST', self::url('anime.domain_name', $path), server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body, JSON_FORCE_OBJECT));
    }

    /**
     * @param list<string> $roles
     */
    private function client(array $roles = ['ROLE_USER_ANIME', 'ROLE_ADMIN_ANIME']): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $this->manager = $this->createStub(EpisodeDownloadManager::class);
        static::getContainer()->set(EpisodeDownloadManager::class, $this->manager);
        // The test environment has no library folder
        static::getContainer()->set(AnimeStorage::class, new AnimeStorage(new LibraryRoots(sys_get_temp_dir() . '/anime-api-test')));
        $this->logIn($client, $this->createUser($roles));

        return $client;
    }

    private function add(KernelBrowser $client, array $body = []): void
    {
        $client->request(
            'POST',
            self::url('anime.domain_name', '/api/downloads'),
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['url' => 'https://www.animeworld.ac/play/show.abc/3'] + $body),
        );
    }
}
