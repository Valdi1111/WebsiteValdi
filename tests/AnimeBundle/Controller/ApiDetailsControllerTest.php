<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Model\SeasonGaps\MissingEpisodes;
use App\AnimeBundle\Model\SeasonGaps\MissingReason;
use App\AnimeBundle\Model\SeasonGaps\SeasonGapsReport;
use App\AnimeBundle\Service\AnimeStorage;
use App\AnimeBundle\Service\SeasonFolderDetails;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use PHPUnit\Framework\MockObject\Stub;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The read-only routes of the detail views through the whole stack: readable by every anime user, 404 when there is
 * nothing to show, and the JSON the drawers read.
 */
class ApiDetailsControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private SeasonFolderDetails&Stub $details;

    public function testSeasonFolderDetailsAnswerTheFullPayload(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);
        $this->details->method('details')->willReturnCallback(fn(string $tracker, int $id): ?array => $tracker === 'myanimelist' && $id === 56738 ? [
            'season' => new SeasonFolder()->setId(56738)->setTracker('myanimelist')->setFolder('/ShinigamiBocchanToKuroMaid/Stagione 1')->setEpisodeOffset(24),
            'title' => 'Shinigami Bocchan to Kuro Maid 3rd Season',
            'shared' => [['id' => 49858, 'title' => 'Shinigami Bocchan to Kuro Maid 2nd Season', 'episode_offset' => 12]],
            'plexmatch' => ['folder' => '/ShinigamiBocchanToKuroMaid', 'status' => 'present', 'content' => "Title: Shinigami Bocchan to Kuro Maid\n"],
            'missing' => new SeasonGapsReport(diskRead: true, first: 25, last: 28, rows: [new MissingEpisodes([26, 27], MissingReason::never_downloaded, 56738), new MissingEpisodes([29, 30], MissingReason::not_out, 56738)])->toArray(),
            'downloads' => ['total' => 0, 'by_state' => [], 'recent' => [], 'limit' => 50],
        ] : null);

        $client->request('GET', self::url('anime.domain_name', '/api/myanimelist/season-folders/56738/details'));

        self::assertResponseIsSuccessful();
        $json = self::jsonResponse($client);
        self::assertSame('/ShinigamiBocchanToKuroMaid/Stagione 1', $json['season']['folder']);
        self::assertSame(24, $json['season']['episode_offset']);
        self::assertSame(12, $json['shared'][0]['episode_offset']);
        self::assertSame('present', $json['plexmatch']['status']);
        self::assertSame([
            'skipped' => null,
            'disk_read' => true,
            'first' => 25,
            'last' => 28,
            'count' => 2,
            'episodes' => '26-27',
            'rows' => [
                ['episodes' => '26-27', 'count' => 2, 'reason' => 'never_downloaded', 'hole' => true, 'anime_id' => 56738, 'download_id' => null, 'state' => null],
                ['episodes' => '29-30', 'count' => 2, 'reason' => 'not_out', 'hole' => false, 'anime_id' => 56738, 'download_id' => null, 'state' => null],
            ],
        ], $json['missing']);
        self::assertSame(50, $json['downloads']['limit']);
    }

    public function testNoSeasonFolderIsA404(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);
        $this->details->method('details')->willReturn(null);

        $client->request('GET', self::url('anime.domain_name', '/api/myanimelist/season-folders/1/details'));

        self::assertResponseStatusCodeSame(404);
    }

    public function testAnimeDownloadsCountEveryTracker(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);
        $calls = [];
        $this->details->method('downloadsSummary')->willReturnCallback(function (string $tracker, int $id, bool $triggerOnly) use (&$calls): array {
            $calls[] = [$tracker, $id, $triggerOnly];

            return ['total' => 2, 'by_state' => ['completed' => 2], 'recent' => [], 'limit' => 50];
        });

        $client->request('GET', self::url('anime.domain_name', '/api/anilist/anime/154587/downloads'));

        self::assertResponseIsSuccessful();
        self::assertSame(['completed' => 2], self::jsonResponse($client)['by_state']);
        self::assertSame([['anilist', 154587, false]], $calls);
    }

    public function testAnUnknownTrackerIsA404(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);

        $client->request('GET', self::url('anime.domain_name', '/api/kitsu/anime/1/downloads'));

        self::assertResponseStatusCodeSame(404);
    }

    public function testAnimeUsersOnly(): void
    {
        $client = $this->client(['ROLE_USER']);

        $client->request('GET', self::url('anime.domain_name', '/api/myanimelist/season-folders/1/details'));
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', self::url('anime.domain_name', '/api/myanimelist/anime/1/downloads'));
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param list<string> $roles
     */
    private function client(array $roles): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $this->details = $this->createStub(SeasonFolderDetails::class);
        static::getContainer()->set(SeasonFolderDetails::class, $this->details);
        // The test environment has no library folder
        static::getContainer()->set(AnimeStorage::class, new AnimeStorage(new LibraryRoots(sys_get_temp_dir() . '/anime-api-test')));
        $this->logIn($client, $this->createUser($roles));

        return $client;
    }
}
