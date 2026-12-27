<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Service\AnimeLibraryGuard;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Exception\AnimeLibraryBusyException;
use App\AnimeBundle\Exception\AutomaticDownloadRefusedException;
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
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Download API through the whole stack: the {results, missing} payload of "Add download" and its choice of episodes,
 * and the user-facing status and message of each error.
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
        yield 'status not chosen' => [new AutomaticDownloadRefusedException('myanimelist', ListAnimeStatus::dropped), 400, 'has the status "dropped"'];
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
