<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\SavedAnimeSettings;
use App\AnimeBundle\Model\ListAnimeStatus;
use App\AnimeBundle\Model\SeasonGaps\MissingEpisodes;
use App\AnimeBundle\Model\SeasonGaps\MissingReason;
use App\AnimeBundle\Model\SeasonGaps\SeasonGapsReport;
use App\AnimeBundle\Repository\HiddenSequelRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\ListAnimeSequelsRepository;
use App\AnimeBundle\Repository\SavedAnimeSettingsRepository;
use App\AnimeBundle\Service\SeasonGaps;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The cards of the dashboard, for the main tracker: the anime with a season folder that miss episodes, each with its own
 * ones, and the sequels that are not in the list, with "Hide".
 */
class ApiDashboardControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string MISSING = '/api/dashboard/missing-episodes';

    private const string SEQUELS = '/api/dashboard/sequels';

    /** @var list<list<mixed>> the tracker, whether the disk was read, whether the session was locked; or what was hidden */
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

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function routes(): iterable
    {
        yield 'missing episodes' => ['GET', self::MISSING];
        yield 'sequels' => ['GET', self::SEQUELS];
        yield 'hide' => ['POST', self::SEQUELS . '/anilist/5/hide'];
        yield 'restore' => ['POST', self::SEQUELS . '/anilist/5/restore'];
    }

    #[DataProvider('routes')]
    public function testOnlyAdminsUseThem(string $method, string $route): void
    {
        $client = $this->client([], ['ROLE_USER_ANIME']);

        $client->request($method, self::url('anime.domain_name', $route));

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheSequelsThatAreInTheListAreLeftOut(): void
    {
        $film = ['id' => 5, 'title' => 'Show: The Film', 'format' => 'movie', 'start_date' => '2020-01-17', 'url' => 'https://anilist.co/anime/5'];
        $announced = ['id' => 6, 'title' => 'Show 3', 'format' => null, 'start_date' => null, 'url' => 'https://anilist.co/anime/6'];
        $client = $this->sequelsClient([
            ['title' => 'Show', 'sequels' => [['id' => 2, 'title' => 'Show 2'] + $film, $film]],
            ['title' => 'Nothing after it', 'sequels' => []],
            ['title' => 'Show: The Series', 'sequels' => [$film, $announced]],
        ], hidden: [6]);

        $client->request('GET', self::url('anime.domain_name', self::SEQUELS));

        self::assertResponseIsSuccessful();
        self::assertSame(['tracker' => 'anilist', 'read' => true, 'rows' => [
            // One row for a sequel of two anime. Its id is also the one of an anime of the other tracker
            $film + ['after' => ['Show', 'Show: The Series'], 'hidden' => false],
            $announced + ['after' => ['Show: The Series'], 'hidden' => true],
        ]], self::jsonResponse($client));
    }

    public function testNothingWasReadYet(): void
    {
        $client = $this->sequelsClient([]);

        $client->request('GET', self::url('anime.domain_name', self::SEQUELS));

        self::assertSame(['tracker' => 'anilist', 'read' => false, 'rows' => []], self::jsonResponse($client));
    }

    public function testASequelIsHiddenAndRestored(): void
    {
        $client = $this->sequelsClient([]);

        $client->request('POST', self::url('anime.domain_name', self::SEQUELS . '/myanimelist/5/hide'));
        self::assertResponseStatusCodeSame(204);
        $client->request('POST', self::url('anime.domain_name', self::SEQUELS . '/myanimelist/5/restore'));
        self::assertResponseStatusCodeSame(204);

        self::assertSame([['hide', 'myanimelist', 5], ['restore', 'myanimelist', 5]], $this->calls);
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
        $list->method('findTitles')->willReturn(['anilist:1' => 'Show', 'anilist:2' => 'Show 2', 'myanimelist:5' => 'Other']);
        static::getContainer()->set(ListAnimeRepository::class, $list);
        $settings = $this->createStub(SavedAnimeSettingsRepository::class);
        $settings->method('get')->willReturn(new SavedAnimeSettings()->setMainTracker('anilist'));
        static::getContainer()->set(SavedAnimeSettingsRepository::class, $settings);
        $this->logIn($client, $this->createUser($roles));

        return $client;
    }

    /**
     * An admin, with a list where the anime 2 of AniList and the 5 of MyAnimeList are
     *
     * @param list<array{title: string, sequels: list<array<string, mixed>>}> $read
     * @param list<int> $hidden
     */
    private function sequelsClient(array $read, array $hidden = []): KernelBrowser
    {
        $client = $this->client([]);
        $sequels = $this->createStub(ListAnimeSequelsRepository::class);
        $sequels->method('findRead')->willReturnMap([['anilist', $read]]);
        static::getContainer()->set(ListAnimeSequelsRepository::class, $sequels);
        $hiddenSequels = $this->createStub(HiddenSequelRepository::class);
        $hiddenSequels->method('findIds')->willReturnMap([['anilist', $hidden]]);
        foreach (['hide', 'restore'] as $method) {
            $hiddenSequels->method($method)->willReturnCallback(function (string $tracker, int $id) use ($method): void {
                $this->calls[] = [$method, $tracker, $id];
            });
        }
        static::getContainer()->set(HiddenSequelRepository::class, $hiddenSequels);

        return $client;
    }
}
