<?php

namespace App\Tests\AnimeBundle\Provider;

use App\AnimeBundle\Exception\ScrapeParsingException;
use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Model\ProviderEpisode;
use App\AnimeBundle\Model\ScrapedEpisode;
use App\AnimeBundle\Model\TrackerIdentifier;
use App\AnimeBundle\Service\Provider\AnimeUnityProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The episodes of an AnimeUnity anime page, on pages reduced from the real ones (Fixtures/animeunity): the one of the
 * URL, or a choice of episodes (only those resolved), or the list of all of them with no link resolved. An episode has
 * a page per language, and a long series is read group by group.
 */
class AnimeUnityProviderTest extends TestCase
{
    private const string SITE = 'https://animeunity.cv';
    private const string ANIME = '/anime/7770-the-apothecary-diaries-3';
    /** The page of the subtitled episode 1; the episodes 1 and 2 are also dubbed (110798, 110913), the 11 is not */
    private const string PAGE = self::ANIME . '/110382';
    private const string EMBED = 'https://embed.example/embed/792443?token=0000&expires=1803502800&canPlayFHD=1&skin=animeunity2';

    /** @var list<string> every URL requested */
    private array $requested = [];

    public function testWithoutAChoiceOnlyTheEpisodeOfTheUrlIsRead(): void
    {
        $provider = $this->provider([self::SITE . self::PAGE => self::fixture('anime.html'), self::EMBED => self::fixture('embed.html')]);

        $episodes = $provider->scrapeEpisodes(new EpisodeDownloadRequest()->setUrl(self::SITE . self::PAGE));

        self::assertCount(1, $episodes);
        self::assertSame(['animeunity', self::PAGE, '1'], [$episodes[0]->getProvider(), $episodes[0]->getEpisodeUrl(), $episodes[0]->getEpisodeNumber()]);
        self::assertSame(61987, $episodes[0]->getTracker('myanimelist')?->getTrackerId());
        self::assertSame(195516, $episodes[0]->getTracker('anilist')?->getTrackerId());
        self::assertSame('KusuriyanoHitorigoto3_Ep_49_SUB_ITA.mp4', $episodes[0]->getFilename());
        self::assertStringStartsWith('https://cdn.example/download/2/a/61/1080p.mp4?token=0000&', (string) $episodes[0]->getDownloadUrl());
        self::assertSame([self::ANIME . '/110798'], $episodes[0]->getOtherLanguageUrls(), 'its dub');
        self::assertSame([self::SITE . self::PAGE, self::EMBED], $this->requested);
    }

    public function testEveryEpisodeInTheLanguageOfTheUrl(): void
    {
        $provider = $this->provider([self::SITE . self::PAGE => self::fixture('anime.html'), self::EMBED => self::fixture('embed.html')], '<html><body></body></html>');

        $episodes = $provider->scrapeEpisodes(new EpisodeDownloadRequest()->setUrl(self::SITE . self::PAGE)->setAll(true));

        self::assertSame([self::PAGE, self::ANIME . '/110479', self::ANIME . '/112647'], array_map(static fn(ScrapedEpisode $e) => $e->getEpisodeUrl(), $episodes));
        self::assertSame([[self::ANIME . '/110798'], [self::ANIME . '/110913'], []], array_map(static fn(ScrapedEpisode $e) => $e->getOtherLanguageUrls(), $episodes));
        // The pages of the others cannot be read here: their missing link does not hide them
        self::assertSame([true, false, false], array_map(static fn(ScrapedEpisode $e): bool => $e->getLinkError() === null, $episodes));
    }

    public function testAChoiceOfEpisodesResolvesOnlyThose(): void
    {
        $chosen = self::ANIME . '/112647';
        $request = new EpisodeDownloadRequest()->setUrl(self::SITE . self::PAGE)->setEpisodeUrls([$chosen]);

        $episodes = $this->provider([
            self::SITE . self::PAGE => self::fixture('anime.html'),
            self::SITE . $chosen => self::page(['id' => 90055, 'number' => '11', 'videos' => [['id' => 112647, 'language' => 'jpn']]], embedUrl: self::EMBED),
            self::EMBED => self::fixture('embed.html'),
        ])->scrapeEpisodes($request);

        self::assertCount(1, $episodes);
        self::assertSame([$chosen, '11'], [$episodes[0]->getEpisodeUrl(), $episodes[0]->getEpisodeNumber()]);
        self::assertNotNull($episodes[0]->getDownloadUrl());
        self::assertSame([self::SITE . self::PAGE, self::SITE . $chosen, self::EMBED], $this->requested);
    }

    public function testTheEpisodesAreListedWithoutResolvingAnyLink(): void
    {
        $list = $this->provider([self::SITE . self::PAGE => self::fixture('anime.html')])->listEpisodes(self::PAGE);

        self::assertSame([['1', self::PAGE, true], ['2', self::ANIME . '/110479', false], ['11', self::ANIME . '/112647', false]], self::rows($list->episodes));
        self::assertSame(61987, $list->trackerId('myanimelist'));
        self::assertSame(195516, $list->trackerId('anilist'));
        self::assertFalse($list->partial);
        self::assertSame([self::SITE . self::PAGE], $this->requested);
    }

    public function testAnEpisodeInAnotherLanguageOnlyIsLeftOut(): void
    {
        $one = ['id' => 1, 'number' => '1', 'videos' => [['id' => 10, 'language' => 'ita'], ['id' => 11, 'language' => 'jpn']]];
        $two = ['id' => 2, 'number' => '2', 'videos' => [['id' => 21, 'language' => 'jpn']]];

        $list = $this->provider([self::SITE . '/anime/1-show/10' => self::page($one, [$one, $two])])->listEpisodes('/anime/1-show/10');

        self::assertSame([['1', '/anime/1-show/10', true]], self::rows($list->episodes));
        self::assertTrue($list->partial);
    }

    public function testTheOtherGroupsOfALongSeriesAreRead(): void
    {
        $episode = static fn(string $number): array => ['id' => (int) $number, 'number' => $number, 'videos' => [['id' => 100 + (int) $number, 'language' => 'jpn']]];
        $group = static fn(string ...$numbers): string => json_encode(['episodes' => array_map($episode, $numbers)]);
        $provider = $this->provider([
            // The numbers 1 to 5 in groups of two; the page has the last group
            self::SITE . '/anime/1-show/105' => self::page($episode('5'), [$episode('5')], ['start' => 5, 'tab_size' => 2, 'total' => 5, 'offset' => 1]),
            self::SITE . '/api/anime/1/episodes?start=1' => $group('1', '2'),
            self::SITE . '/api/anime/1/episodes?start=3' => $group('3-4'),
        ]);

        $list = $provider->listEpisodes('/anime/1-show/105');

        self::assertSame(['1', '2', '3-4', '5'], array_column(self::rows($list->episodes), 0));
        self::assertFalse($list->partial);

        // The episode of the URL alone does not need them
        $this->requested = [];
        $provider->scrapeEpisodes(new EpisodeDownloadRequest()->setUrl(self::SITE . '/anime/1-show/105'));
        self::assertSame([self::SITE . '/anime/1-show/105'], $this->requested);
    }

    public function testTheLatestSubtitledEpisodesOldestFirst(): void
    {
        $provider = $this->provider([self::SITE . '/api/home/latest-episodes?per_page=20&page=1&language=sub' => self::fixture('latest-episodes.json')]);

        self::assertSame(
            ['/anime/7780-even-the-student-council-has-its-holes/113049', '/anime/7857-horror-collector/113050', '/anime/8204-huo-wang/113052'],
            $provider->fetchLatestEpisodeUrls(),
        );
    }

    public function testAHomeWithoutTheListIsNotAnEmptyList(): void
    {
        $this->expectException(ScrapeParsingException::class);

        $this->provider([], '<html><body>For sale</body></html>')->fetchLatestEpisodeUrls();
    }

    public function testTheTrackersTakeOnePageOnly(): void
    {
        $trackers = $this->provider([self::SITE . self::PAGE => self::fixture('anime.html')])->fetchTrackers(self::PAGE);

        self::assertSame([['myanimelist', 61987], ['anilist', 195516]], array_map(static fn(TrackerIdentifier $t): array => [$t->getTracker(), $t->getTrackerId()], $trackers));
        self::assertSame([self::SITE . self::PAGE], $this->requested);
    }

    public function testAnAnimeWithoutEpisodesIsAnEmptyList(): void
    {
        $provider = $this->provider([self::SITE . '/anime/1-show' => self::page(null, [], ['start' => 0, 'tab_size' => 120, 'total' => 0, 'offset' => 0])]);

        self::assertSame([], $provider->listEpisodes('/anime/1-show')->episodes);
        self::assertSame([], $provider->scrapeEpisodes(new EpisodeDownloadRequest()->setUrl(self::SITE . '/anime/1-show')));
    }

    public static function otherPages(): iterable
    {
        yield 'no data' => ['<html><body><div id="app"></div></body></html>'];
        yield 'a parked domain' => ['<html><body>For sale</body></html>'];
        yield 'the old site' => ['<html><body><video-player anime="{}" episodes="[]"></video-player></body></html>'];
    }

    #[DataProvider('otherPages')]
    public function testAPageWithoutTheAnimeCannotBeRead(string $page): void
    {
        $this->expectException(ScrapeParsingException::class);

        $this->provider([self::SITE . self::PAGE => $page])->listEpisodes(self::PAGE);
    }

    /**
     * @param list<ProviderEpisode> $episodes
     * @return list<array{0: string, 1: string, 2: bool}>
     */
    private static function rows(array $episodes): array
    {
        return array_map(static fn(ProviderEpisode $e): array => [$e->number, $e->episodeUrl, $e->current], $episodes);
    }

    private static function fixture(string $name): string
    {
        return file_get_contents(__DIR__ . '/../Fixtures/animeunity/' . $name);
    }

    /**
     * A made up anime page ("1-show") at the first video of $episode.
     */
    private static function page(?array $episode, ?array $episodes = null, array $group = ['start' => 1, 'tab_size' => 120, 'total' => 12, 'offset' => 1], ?string $embedUrl = null): string
    {
        return sprintf('<html><body><div id="app" data-page="%s"></div></body></html>', htmlspecialchars(json_encode(['component' => 'Anime', 'props' => [
            'anime' => ['id' => 1, 'slug' => 'show', 'mal_id' => null, 'anilist_id' => null],
            'episode' => $episode,
            'video' => $episode['videos'][0] ?? null,
            'loadedEpisodes' => ['episodes' => $episodes ?? [$episode], ...$group],
            'embedUrl' => $embedUrl,
        ]])));
    }

    /**
     * @param array<string, string> $pages by URL
     * @param ?string $other every other page; null: no other page may be read
     */
    private function provider(array $pages, ?string $other = null): AnimeUnityProvider
    {
        $client = new MockHttpClient(function (string $method, string $url) use ($pages, $other): MockResponse {
            $this->requested[] = $url;
            $body = $pages[$url] ?? $other ?? self::fail("Unexpected request: $url");

            return new MockResponse($body, ['response_headers' => ['content-type' => $body[0] === '{' ? 'application/json' : 'text/html; charset=utf-8']]);
        });

        return new AnimeUnityProvider($client, '/^https:\/\/animeunity\.cv/', self::SITE);
    }
}
