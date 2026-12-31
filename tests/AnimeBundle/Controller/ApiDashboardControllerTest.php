<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\SavedAnimeSettings;
use App\AnimeBundle\Model\ListAnimeStatus;
use App\AnimeBundle\Model\SeasonGaps\MissingEpisodes;
use App\AnimeBundle\Model\SeasonGaps\MissingReason;
use App\AnimeBundle\Model\SeasonGaps\SeasonGapsReport;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SavedAnimeSettingsRepository;
use App\AnimeBundle\Service\SeasonGaps;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The missing episodes of the dashboard: the anime of the main tracker with a season folder, each with its own episodes.
 */
class ApiDashboardControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string MISSING = '/api/dashboard/missing-episodes';

    /** @var list<array{string, bool, bool}> the tracker, whether the disk was read, whether the session was locked */
    private array $calls = [];

    public function testEachAnimeHasItsOwnMissingEpisodesByReason(): void
    {
        // Two anime in one folder: the season folders table counts the whole folder for both
        $shared = new SeasonGapsReport(diskRead: true, first: 1, last: 24, rows: [
            new MissingEpisodes([1], MissingReason::file_missing, 1, 71),
            new MissingEpisodes([2], MissingReason::file_missing, 1, 72),
            new MissingEpisodes([3], MissingReason::never_downloaded, 1),
            new MissingEpisodes([4], MissingReason::failed, 1, 74),
            new MissingEpisodes([5], MissingReason::file_missing, 1, 75),
            new MissingEpisodes([6], MissingReason::removed, 1, 76),
            new MissingEpisodes([13, 14], MissingReason::never_downloaded, 2),
            new MissingEpisodes([25, 26], MissingReason::not_out, 2),
            // Before the first episode of both
            new MissingEpisodes([0], MissingReason::never_downloaded, null),
        ]);
        $client = $this->client([
            1 => $shared,
            2 => $shared,
            // Nothing that counts as missing
            3 => new SeasonGapsReport(diskRead: true, rows: [new MissingEpisodes([12], MissingReason::not_out, 3), new MissingEpisodes([11], MissingReason::in_progress, 3, 80)]),
            // A film
            4 => new SeasonGapsReport(SeasonGapsReport::SKIPPED_FILM),
        ]);

        $client->request('GET', self::url('anime.domain_name', self::MISSING));

        self::assertResponseIsSuccessful();
        self::assertSame([
            'tracker' => 'anilist',
            'disk_read' => true,
            'rows' => [
                ['id' => 1, 'title' => 'Show', 'status' => 'completed', 'count' => 5, 'not_out' => 0, 'reasons' => [
                    ['reason' => 'failed', 'count' => 1, 'episodes' => '4'],
                    ['reason' => 'file_missing', 'count' => 3, 'episodes' => '1-2, 5'],
                    ['reason' => 'never_downloaded', 'count' => 1, 'episodes' => '3'],
                ]],
                // Not in the list any more
                ['id' => 2, 'title' => null, 'status' => null, 'count' => 2, 'not_out' => 2, 'reasons' => [
                    ['reason' => 'never_downloaded', 'count' => 2, 'episodes' => '13-14'],
                ]],
            ],
        ], self::jsonResponse($client));
        // The main tracker of the settings, with its files. A slow disk does not hold the other requests of the user
        self::assertSame([['anilist', true, false]], $this->calls);
    }

    public function testALibraryThatCannotBeReadIsSaid(): void
    {
        $client = $this->client([
            1 => new SeasonGapsReport(diskRead: false, rows: [new MissingEpisodes([1], MissingReason::never_downloaded, 1)]),
            4 => new SeasonGapsReport(SeasonGapsReport::SKIPPED_FILM),
        ]);

        $client->request('GET', self::url('anime.domain_name', self::MISSING));

        self::assertResponseIsSuccessful();
        self::assertFalse(self::jsonResponse($client)['disk_read']);
    }

    public function testOnlyAdminsReadIt(): void
    {
        $client = $this->client([], ['ROLE_USER_ANIME']);

        $client->request('GET', self::url('anime.domain_name', self::MISSING));

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param array<int, SeasonGapsReport> $reports by anime id
     * @param list<string> $roles
     */
    private function client(array $reports, array $roles = ['ROLE_USER_ANIME', 'ROLE_ADMIN_ANIME']): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $gaps = $this->createStub(SeasonGaps::class);
        $gaps->method('forTracker')->willReturnCallback(function (string $tracker, bool $readDisk = false) use ($reports): array {
            $this->calls[] = [$tracker, $readDisk, static::getContainer()->get('request_stack')->getSession()->isStarted()];

            return $reports;
        });
        static::getContainer()->set(SeasonGaps::class, $gaps);
        $list = $this->createStub(ListAnimeRepository::class);
        $list->method('findBy')->willReturn([new ListAnime()->setId(1)->setTracker('anilist')->setTitle('Show')->setStatus(ListAnimeStatus::completed)]);
        static::getContainer()->set(ListAnimeRepository::class, $list);
        $settings = $this->createStub(SavedAnimeSettingsRepository::class);
        $settings->method('get')->willReturn(new SavedAnimeSettings()->setMainTracker('anilist'));
        static::getContainer()->set(SavedAnimeSettingsRepository::class, $settings);
        $this->logIn($client, $this->createUser($roles));

        return $client;
    }
}
