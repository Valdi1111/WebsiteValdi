<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Exception\AnimeLibraryBusyException;
use App\AnimeBundle\Exception\InvalidEpisodeNumberException;
use App\AnimeBundle\Exception\SiteUnavailableException;
use App\AnimeBundle\Model\EpisodeDownloadOutcome;
use App\AnimeBundle\Model\EpisodeDownloadResult;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Service\AnimeStorage;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Download API through the whole stack: results payload, and the user-facing status and message of each error.
 */
class ApiDownloadsControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private EpisodeDownloadManager $manager;

    public function testAddAnswersOneResultPerEpisode(): void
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
        self::assertSame('rejected_provider', $json[0]['outcome']);
        self::assertSame('The series follows animeunity.', $json[0]['message']);
        self::assertSame('rejected_provider', $json[0]['download']['state']);
        self::assertSame('Show_Ep_03_SUB_ITA.mp4', $json[0]['download']['file']);
    }

    /**
     * @return iterable<string, array{0: \Throwable, 1: int, 2: string}>
     */
    public static function errorProvider(): iterable
    {
        yield 'library busy' => [new AnimeLibraryBusyException(), 409, 'Another operation on the anime library is running'];
        yield 'negative episode' => [new InvalidEpisodeNumberException('5', -12), 400, 'would have a negative number'];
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

    public function testSeasonFolderDownloadsWithoutFile(): void
    {
        $client = $this->client();
        $waiting = new EpisodeDownload()->setProvider('animeworld')->setEpisodeUrl('/play/show.abc/4')->setEpisode('4')
            ->setFolder('/Show/Stagione 1')->setState(EpisodeDownloadState::error_starting);
        $refused = new EpisodeDownload()->setProvider('animeunity')->setEpisodeUrl('/anime/1-show/5')->setEpisode('5')
            ->setState(EpisodeDownloadState::rejected_provider);
        $repository = $this->createStub(EpisodeDownloadRepository::class);
        $repository->method('findByTracker')->willReturn([$waiting, $refused]);
        static::getContainer()->set(EpisodeDownloadRepository::class, $repository);

        $client->request('GET', self::url('anime.domain_name', '/api/myanimelist/season-folders/42/downloads'));

        self::assertResponseIsSuccessful();
        self::assertSame([false, false], array_column(self::jsonResponse($client), 'file_exists'));
    }

    private function client(): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $this->manager = $this->createStub(EpisodeDownloadManager::class);
        static::getContainer()->set(EpisodeDownloadManager::class, $this->manager);
        // The test environment has no library folder
        static::getContainer()->set(AnimeStorage::class, new AnimeStorage(sys_get_temp_dir() . '/anime-api-test'));
        $this->logIn($client, $this->createUser(['ROLE_USER_ANIME', 'ROLE_ADMIN_ANIME']));

        return $client;
    }

    private function add(KernelBrowser $client): void
    {
        $client->request(
            'POST',
            self::url('anime.domain_name', '/api/downloads'),
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['url' => 'https://www.animeworld.ac/play/show.abc/3']),
        );
    }
}
