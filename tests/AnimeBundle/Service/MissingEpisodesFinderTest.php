<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Exception\UnsupportedWebsiteException;
use App\AnimeBundle\Model\SeasonGaps\MissingEpisodes;
use App\AnimeBundle\Model\SeasonGaps\MissingReason;
use App\AnimeBundle\Model\SeasonGaps\SeasonGapsReport;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\AnimeProviderLocator;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\MissingEpisodesFinder;
use App\AnimeBundle\Service\Provider\AnimeUnityProvider;
use App\AnimeBundle\Service\Provider\AnimeWorldProvider;
use App\AnimeBundle\Service\SeasonFolderDetails;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The missing episodes looked for on the provider page: which page is read, and which of its episodes fill the holes of
 * the folder once the offset is added.
 */
class MissingEpisodesFinderTest extends TestCase
{
    private const string SITE = 'https://www.animeworld.ac';

    private ?EpisodeDownload $latest = null;
    /** The body of every page of the sites; null: they answer with an error */
    private ?string $page;
    /** @var list<string> URLs of the pages read */
    private array $read = [];

    protected function setUp(): void
    {
        $this->latest = new EpisodeDownload()->setProvider('animeworld')->setEpisodeUrl('/play/show.abc/ep9');
        $this->page = self::animeWorld(['1', '2', '3', '4']);
    }

    public function testAnUnknownAnimeAnswersNull(): void
    {
        self::assertNull($this->finder([3])->find('myanimelist', 404));
    }

    public function testTheEpisodesOfThePageAreMatchedWithTheOffset(): void
    {
        // Episodes 13-16 of the folder are 1-4 of the page
        $answer = $this->finder([14, 15, 18], offset: 12)->find('myanimelist', 1);

        self::assertSame([self::SITE . '/play/show.abc/ep9'], $this->read);
        self::assertSame('ready', $answer['status']);
        self::assertSame('animeworld', $answer['provider']);
        self::assertSame(self::SITE . '/play/show.abc/ep9', $answer['page_url']);
        self::assertSame([
            ['episode_url' => '/play/show.abc/n2', 'provider_episode' => '2', 'episodes' => '14'],
            ['episode_url' => '/play/show.abc/n3', 'provider_episode' => '3', 'episodes' => '15'],
        ], $answer['episodes']);
        self::assertSame(['14-15, 18', '14-15', '18'], [$answer['missing'], $answer['found'], $answer['not_found']]);
        self::assertSame(4, $answer['listed']);
        self::assertFalse($answer['partial']);
    }

    public function testAMultiEpisodeOfThePageFillsMoreHoles(): void
    {
        $this->page = self::animeWorld(['1', '2-3', '3.5', 'OVA']);

        $answer = $this->finder([2, 3])->find('myanimelist', 1);

        self::assertSame([['episode_url' => '/play/show.abc/n2-3', 'provider_episode' => '2-3', 'episodes' => '2-3']], $answer['episodes']);
        self::assertSame('', $answer['not_found']);
    }

    public function testANegativeOffsetSkipsTheEpisodesBelowZero(): void
    {
        $this->page = self::animeWorld(['1', '13', '14']);

        $answer = $this->finder([2], offset: -12)->find('myanimelist', 1);

        self::assertSame(['/play/show.abc/n14'], array_column($answer['episodes'], 'episode_url'));
    }

    public function testOnlyTheEpisodesNeverDownloadedAreLookedFor(): void
    {
        $rows = [
            new MissingEpisodes([1], MissingReason::failed, 1, 71),
            new MissingEpisodes([2], MissingReason::never_downloaded, 1),
            new MissingEpisodes([4], MissingReason::removed, 1, 72),
        ];

        $answer = $this->finder($rows)->find('myanimelist', 1);

        self::assertSame('2', $answer['missing']);
        self::assertSame(['/play/show.abc/n2'], array_column($answer['episodes'], 'episode_url'));
    }

    public function testAnEpisodeThatMayNotBeOutIsOfferedWhenThePageHasIt(): void
    {
        $rows = [new MissingEpisodes([2], MissingReason::never_downloaded, 1), new MissingEpisodes([4, 5, 6], MissingReason::not_out, 1)];

        $answer = $this->finder($rows)->find('myanimelist', 1);

        self::assertSame(['/play/show.abc/n2', '/play/show.abc/n4'], array_column($answer['episodes'], 'episode_url'));
        self::assertSame(['2', '4-6', '2, 4'], [$answer['missing'], $answer['not_out'], $answer['found']]);
        self::assertSame('', $answer['not_found'], '5 and 6 are not out: nothing to say about them');

        // Nothing else is missing: the page is read all the same
        $answer = $this->finder([new MissingEpisodes([5], MissingReason::not_out, 1)])->find('myanimelist', 1);
        self::assertSame(['ready', [], '', '5'], [$answer['status'], $answer['episodes'], $answer['missing'], $answer['not_out']]);
    }

    public function testAnAnimeWithoutSeasonFolderHasTheNumbersOfTheProvider(): void
    {
        $answer = $this->finder([3], offset: null)->find('myanimelist', 1);

        self::assertSame(['/play/show.abc/n3'], array_column($answer['episodes'], 'episode_url'));
    }

    public function testNothingMissingReadsNoPage(): void
    {
        self::assertSame('nothing_missing', $this->finder([])->find('myanimelist', 1)['status']);
        self::assertSame([], $this->read);
    }

    public function testNothingIsLookedForWhenTheFilesAreUnknown(): void
    {
        // Episode 3 may be a file added by hand, without download
        $answer = $this->finder([3], report: new SeasonGapsReport(diskRead: false, first: 1, last: 4, rows: [new MissingEpisodes([3], MissingReason::never_downloaded, 1)]))
            ->find('myanimelist', 1);

        self::assertSame(['library_unreachable', '', []], [$answer['status'], $answer['missing'], $answer['episodes']]);
        self::assertNotNull($answer['message']);
        self::assertSame([], $this->read);
    }

    public function testASkippedFolderHasNothingMissing(): void
    {
        // A film: its folder is never read, which says nothing about the library
        self::assertSame('nothing_missing', $this->finder([], report: new SeasonGapsReport(SeasonGapsReport::SKIPPED_FILM))->find('myanimelist', 1)['status']);
    }

    public function testWithoutADownloadThePageIsAsked(): void
    {
        $this->latest = null;

        $answer = $this->finder([3])->find('myanimelist', 1);

        self::assertSame(['no_page', null, '3', ''], [$answer['status'], $answer['page_url'], $answer['missing'], $answer['not_found']]);
        self::assertNotNull($answer['message']);
        // The one the user gives is used instead
        self::assertSame('ready', $this->finder([3])->find('myanimelist', 1, self::SITE . '/play/other.xyz/ep1')['status']);
        self::assertSame([self::SITE . '/play/other.xyz/ep1'], $this->read);
    }

    public function testAProviderThatNoLongerExistsGivesNoPage(): void
    {
        $this->latest = new EpisodeDownload()->setProvider('gone')->setEpisodeUrl('/x/1');

        self::assertSame('no_page', $this->finder([3])->find('myanimelist', 1)['status']);
    }

    public function testAPageThatCannotBeReadIsNotAnError(): void
    {
        $this->page = null;

        $answer = $this->finder([3])->find('myanimelist', 1);

        self::assertSame('unreadable', $answer['status']);
        self::assertSame(self::SITE . '/play/show.abc/ep9', $answer['page_url']);
        self::assertSame('', $answer['not_found'], 'nothing is known about the page');

        $this->page = '<html><body>Not found</body></html>';
        self::assertSame('unreadable', $this->finder([3])->find('myanimelist', 1)['status']);
    }

    public function testThePageOfAnotherAnimeIsRefused(): void
    {
        $this->page = self::animeWorld(['3'], '<a id="mal-button" href="https://myanimelist.net/anime/2"></a>');
        self::assertSame(['other_anime', []], array_values(array_intersect_key($this->finder([3])->find('myanimelist', 1), ['status' => 0, 'episodes' => 0])));

        // Its own page, and a page that does not say its id on this tracker
        $this->page = self::animeWorld(['3'], '<a id="mal-button" href="https://myanimelist.net/anime/1"></a>');
        self::assertSame('ready', $this->finder([3])->find('myanimelist', 1)['status']);
        $this->page = self::animeWorld(['3'], '<a id="anilist-button" href="https://anilist.co/anime/2"></a>');
        self::assertSame('ready', $this->finder([3])->find('myanimelist', 1)['status']);
    }

    public function testAPageThatLeavesEpisodesOutSaysSo(): void
    {
        $this->latest = new EpisodeDownload()->setProvider('animeunity')->setEpisodeUrl('/anime/1-show/10');
        // The page is the one of the dubbed episode 1; the episode 4 has no dub
        $episodes = array_map(static fn(int $n, string $language): array => ['id' => $n, 'number' => (string) $n, 'videos' => [['id' => $n * 10, 'language' => $language]]], [1, 3, 4], ['ita', 'ita', 'jpn']);
        $this->page = sprintf('<html><body><div id="app" data-page="%s"></div></body></html>', htmlspecialchars(json_encode(['props' => [
            'anime' => ['id' => 1, 'slug' => 'show'],
            'episode' => $episodes[0],
            'video' => $episodes[0]['videos'][0],
            'loadedEpisodes' => ['episodes' => $episodes, 'start' => 1, 'tab_size' => 120, 'total' => 4, 'offset' => 1],
        ]])));

        $answer = $this->finder([3, 4])->find('myanimelist', 1);

        self::assertTrue($answer['partial']);
        self::assertSame(['animeunity', '4'], [$answer['provider'], $answer['not_found']]);
        self::assertSame(['/anime/1-show/30'], array_column($answer['episodes'], 'episode_url'));
    }

    public function testAUrlOfAnotherSiteIsRefused(): void
    {
        $this->expectException(UnsupportedWebsiteException::class);

        $this->finder([3])->find('myanimelist', 1, 'https://example.com/play/show.abc/ep1');
    }

    /**
     * @param list<int>|list<MissingEpisodes> $missing numbers never downloaded of anime 1, or the rows of the report
     * @param ?int $offset of the season folder, null when the anime has none
     * @param ?SeasonGapsReport $report the whole report, instead of the one with these rows
     */
    private function finder(array $missing, ?int $offset = 0, ?SeasonGapsReport $report = null): MissingEpisodesFinder
    {
        $rows = array_map(static fn(int|MissingEpisodes $row): MissingEpisodes => is_int($row) ? new MissingEpisodes([$row], MissingReason::never_downloaded, 1) : $row, $missing);
        $season = $offset === null ? null : new SeasonFolder()->setId(1)->setTracker('myanimelist')->setFolder('/Show/Stagione 1')->setEpisodeOffset($offset);

        $seasons = $this->createStub(SeasonFolderRepository::class);
        $seasons->method('findOneBy')->willReturnCallback(static fn(array $criteria): ?SeasonFolder => $criteria === ['tracker' => 'myanimelist', 'id' => 1] ? $season : null);
        $details = $this->createStub(SeasonFolderDetails::class);
        $details->method('animeGaps')->willReturnCallback(static fn(string $tracker, int $id): ?SeasonGapsReport => $id === 1 ? ($report ?? new SeasonGapsReport(diskRead: true, first: 1, last: 99, rows: $rows)) : null);
        $downloads = $this->createStub(EpisodeDownloadRepository::class);
        $downloads->method('findLatestAccepted')->willReturnCallback(fn(string $tracker, int $id, bool $triggerOnly): ?EpisodeDownload => $triggerOnly ? self::fail('Any tracker of the download will do') : $this->latest);

        // The real providers on made up pages
        $site = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->read[] = $url;

            return $this->page === null
                ? new MockResponse('', ['http_code' => 404])
                : new MockResponse($this->page, ['response_headers' => ['content-type' => 'text/html; charset=utf-8']]);
        });
        $node = new MockHttpClient(static fn() => self::fail('No download link is resolved'));
        $providers = new AnimeProviderLocator(new ServiceLocator([
            'animeworld' => static fn() => new AnimeWorldProvider($site, $node, '/^https:\/\/www\.animeworld\.ac/', self::SITE),
            'animeunity' => static fn() => new AnimeUnityProvider($site, '/^https:\/\/animeunity\.cv/', 'https://animeunity.cv'),
        ]));

        return new MissingEpisodesFinder($seasons, $details, $downloads, $providers, new EpisodeNumberCalculator());
    }

    /**
     * An AnimeWorld page that lists these episodes ("/play/show.abc/n<number>").
     *
     * @param list<string> $numbers
     */
    private static function animeWorld(array $numbers, string $trackers = ''): string
    {
        $items = array_map(static fn(string $n): string => sprintf('<li class="episode"><a href="/play/show.abc/n%1$s" data-episode-num="%1$s">%1$s</a></li>', $n), $numbers);

        return sprintf('<html><body>%s<div class="server active"><ul class="episodes range">%s</ul></div></body></html>', $trackers, implode('', $items));
    }
}
