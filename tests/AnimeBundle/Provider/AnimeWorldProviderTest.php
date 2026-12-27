<?php

namespace App\Tests\AnimeBundle\Provider;

use App\AnimeBundle\Exception\ScrapeParsingException;
use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Model\ProviderEpisode;
use App\AnimeBundle\Model\ScrapedEpisode;
use App\AnimeBundle\Service\Provider\AnimeWorldProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The download link and file name of an AnimeWorld episode, from the URL the node service extracts from the player,
 * and which episodes of an anime page are read: the one of the URL, or a choice of episodes (only those resolved), or the
 * list of all of them with no link resolved.
 */
class AnimeWorldProviderTest extends TestCase
{
    public static function urls(): iterable
    {
        yield 'plain' => ['https://srv18.example.net/DDL/ANIME/Show/Show_Ep_01_SUB_ITA.mp4', 'https://srv18.example.net/DDL/ANIME/Show/Show_Ep_01_SUB_ITA.mp4', 'Show_Ep_01_SUB_ITA.mp4'];
        yield 'trailing question mark' => ['https://srv18.example.net/DDL/ANIME/Show/Show_Ep_01_SUB_ITA.mp4?', 'https://srv18.example.net/DDL/ANIME/Show/Show_Ep_01_SUB_ITA.mp4?', 'Show_Ep_01_SUB_ITA.mp4'];
        yield 'query string and fragment' => ['https://srv18.example.net/DDL/ANIME/Show/Show_Ep_01_SUB_ITA.mp4?token=a/b#t=1', 'https://srv18.example.net/DDL/ANIME/Show/Show_Ep_01_SUB_ITA.mp4?token=a/b#t=1', 'Show_Ep_01_SUB_ITA.mp4'];
        yield 'download-file.php' => ['https://srv18.example.net/DDL/ANIME/Show/download-file.php?id=Show_Ep_01_SUB_ITA.mp4', 'https://srv18.example.net/DDL/ANIME/Show/Show_Ep_01_SUB_ITA.mp4', 'Show_Ep_01_SUB_ITA.mp4'];
    }

    #[DataProvider('urls')]
    public function testTheFileNameHasNoQueryString(string $extracted, string $downloadUrl, string $filename): void
    {
        $link = $this->provider($extracted)->resolveEpisodeFile('/play/show.ab12/xYz9');

        self::assertSame($downloadUrl, $link->getDownloadUrl());
        self::assertSame($filename, $link->getFilename());
    }

    public function testAUrlWithoutFileNameIsRefused(): void
    {
        $this->expectException(ScrapeParsingException::class);

        $this->provider('https://srv18.example.net/DDL/ANIME/Show/?')->resolveEpisodeFile('/play/show.ab12/xYz9');
    }

    public function testWithoutAChoiceOnlyTheEpisodeOfTheUrlIsRead(): void
    {
        [$provider, $resolved] = $this->pageProvider();

        $episodes = $provider->scrapeEpisodes(new EpisodeDownloadRequest()->setUrl('https://www.animeworld.ac/play/show.ab12/ep1'));

        self::assertSame(['/play/show.ab12/ep1'], array_map(static fn(ScrapedEpisode $e) => $e->getEpisodeUrl(), $episodes));
        self::assertSame(['ep1'], $resolved->getArrayCopy());
    }

    public function testAChoiceOfEpisodesResolvesOnlyThoseAnywhereOnThePage(): void
    {
        [$provider, $resolved] = $this->pageProvider();
        // The URL points to episode 1, the choice is episode 3: every episode of the page is looked at
        $request = new EpisodeDownloadRequest()->setUrl('https://www.animeworld.ac/play/show.ab12/ep1')->setEpisodeUrls(['/play/show.ab12/ep3']);

        $episodes = $provider->scrapeEpisodes($request);

        self::assertCount(1, $episodes);
        self::assertSame('/play/show.ab12/ep3', $episodes[0]->getEpisodeUrl());
        self::assertSame('3', $episodes[0]->getEpisodeNumber());
        self::assertSame('Show_Ep_03_SUB_ITA.mp4', $episodes[0]->getFilename());
        // Only the chosen episode asked the node service for its link
        self::assertSame(['ep3'], $resolved->getArrayCopy());
    }

    public function testAnEpisodeWithoutAVideoYetDoesNotHideTheOthers(): void
    {
        [$provider] = $this->pageProvider(withoutVideo: 'ep3');

        $episodes = $provider->scrapeEpisodes(new EpisodeDownloadRequest()->setUrl('https://www.animeworld.ac/play/show.ab12/ep1')->setAll(true));

        self::assertSame(['Show_Ep_01_SUB_ITA.mp4', 'Show_Ep_02_SUB_ITA.mp4', null], array_map(static fn(ScrapedEpisode $e): ?string => $e->getFilename(), $episodes));
        self::assertNull($episodes[0]->getLinkError());
        self::assertStringContainsString('empty URL', (string) $episodes[2]->getLinkError());
    }

    public function testTheEpisodesAreListedWithoutResolvingAnyLink(): void
    {
        [$provider, $resolved] = $this->pageProvider();

        $list = $provider->listEpisodes('/play/show.ab12/ep1');

        self::assertSame([['1', '/play/show.ab12/ep1', true], ['2', '/play/show.ab12/ep2', false], ['3', '/play/show.ab12/ep3', false]],
            array_map(static fn(ProviderEpisode $e): array => [$e->number, $e->episodeUrl, $e->current], $list->episodes));
        self::assertSame(4242, $list->trackerId('myanimelist'));
        self::assertNull($list->trackerId('anilist'));
        self::assertFalse($list->partial);
        self::assertSame([], $resolved->getArrayCopy());
    }

    public function testAPageWithoutEpisodesIsAnEmptyList(): void
    {
        $site = new MockHttpClient(new MockResponse('<html><body><p>Not found</p></body></html>', ['response_headers' => ['content-type' => 'text/html; charset=utf-8']]));
        $provider = new AnimeWorldProvider($site, new MockHttpClient(), '/^https:\/\/www\.animeworld\.ac/', 'https://www.animeworld.ac');

        self::assertSame([], $provider->listEpisodes('/play/show.ab12/ep1')->episodes);
    }

    /**
     * A provider on an anime page with three episodes (the first one active); the node service answers a file named
     * after the episode and records which episode tokens it resolved.
     *
     * @param string|null $withoutVideo token of an episode whose player page has no video yet
     *
     * @return array{0: AnimeWorldProvider, 1: \ArrayObject<int, string>}
     */
    private function pageProvider(?string $withoutVideo = null): array
    {
        $page = <<<'HTML'
            <html><body>
            <a id="mal-button" href="https://myanimelist.net/anime/4242"></a>
            <div class="server active"><ul class="episodes range">
            <li class="episode"><a class="active" href="/play/show.ab12/ep1" data-episode-num="1">1</a></li>
            <li class="episode"><a href="/play/show.ab12/ep2" data-episode-num="2">2</a></li>
            <li class="episode"><a href="/play/show.ab12/ep3" data-episode-num="3">3</a></li>
            </ul></div>
            </body></html>
            HTML;
        $resolved = new \ArrayObject();
        $node = new MockHttpClient(static function (string $method, string $url) use ($resolved, $withoutVideo): JsonMockResponse {
            preg_match('/id(?:=|%3D)ep(\d+)/', $url, $matches);
            $resolved[] = 'ep' . $matches[1];
            if ('ep' . $matches[1] === $withoutVideo) {
                return new JsonMockResponse(['ok' => true, 'url' => null]);
            }

            return new JsonMockResponse(['url' => sprintf('https://cdn.example/Show_Ep_%02d_SUB_ITA.mp4', $matches[1])]);
        });
        $site = new MockHttpClient(new MockResponse($page, ['response_headers' => ['content-type' => 'text/html; charset=utf-8']]));

        return [new AnimeWorldProvider($site, $node, '/^https:\/\/www\.animeworld\.ac/', 'https://www.animeworld.ac'), $resolved];
    }

    private function provider(string $extracted): AnimeWorldProvider
    {
        return new AnimeWorldProvider(
            new MockHttpClient(),
            new MockHttpClient(new JsonMockResponse(['url' => $extracted])),
            '/^https:\/\/www\.animeworld\.ac/',
            'https://www.animeworld.ac',
        );
    }
}
