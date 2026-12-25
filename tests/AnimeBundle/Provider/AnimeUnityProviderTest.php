<?php

namespace App\Tests\AnimeBundle\Provider;

use App\AnimeBundle\Exception\ScrapeParsingException;
use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Model\ProviderEpisode;
use App\AnimeBundle\Model\ScrapedEpisode;
use App\AnimeBundle\Service\Provider\AnimeUnityProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The episodes of an AnimeUnity anime page: every episode of the page, or only a choice of them, whose links are the
 * only ones resolved; or their list alone, with no link resolved.
 */
class AnimeUnityProviderTest extends TestCase
{
    private const string PAGE = <<<'HTML'
        <html><body>
        <video-player anime='{"id":1,"slug":"show","mal_id":4242}'
            episodes='[{"id":10,"number":"1"},{"id":11,"number":"2"},{"id":12,"number":"3"}]'
            episode='{"id":10}' embed_url="https://vix.example/embed/10"></video-player>
        </body></html>
        HTML;

    /** @var list<string> every URL requested */
    private array $requested = [];

    public function testEveryEpisodeOfThePageWithoutAChoice(): void
    {
        $episodes = $this->provider()->scrapeEpisodes(new EpisodeDownloadRequest()->setUrl('https://www.animeunity.so/anime/1-show/10'));

        self::assertSame(['/anime/1-show/10', '/anime/1-show/11', '/anime/1-show/12'], array_map(static fn(ScrapedEpisode $e) => $e->getEpisodeUrl(), $episodes));
    }

    public function testAChoiceOfEpisodesResolvesOnlyThose(): void
    {
        $request = new EpisodeDownloadRequest()->setUrl('https://www.animeunity.so/anime/1-show/10')->setEpisodeUrls(['/anime/1-show/12']);

        $episodes = $this->provider()->scrapeEpisodes($request);

        self::assertCount(1, $episodes);
        self::assertSame('/anime/1-show/12', $episodes[0]->getEpisodeUrl());
        self::assertSame('3', $episodes[0]->getEpisodeNumber());
        // The anime page, then only the page of the chosen episode (its link cannot be read here: it stays a link error)
        self::assertSame(['https://www.animeunity.so/anime/1-show/10', 'https://www.animeunity.so/anime/1-show/12'], $this->requested);
        self::assertNotNull($episodes[0]->getLinkError());
    }

    public function testTheEpisodesAreListedWithoutResolvingAnyLink(): void
    {
        $list = $this->provider()->listEpisodes('/anime/1-show/10');

        self::assertSame([['1', '/anime/1-show/10', true], ['2', '/anime/1-show/11', false], ['3', '/anime/1-show/12', false]],
            array_map(static fn(ProviderEpisode $e): array => [$e->number, $e->episodeUrl, $e->current], $list->episodes));
        self::assertSame(4242, $list->trackerId('myanimelist'));
        self::assertNull($list->trackerId('anilist'));
        self::assertFalse($list->partial);
        self::assertSame(['https://www.animeunity.so/anime/1-show/10'], $this->requested);
    }

    public function testAFullPageMayLeaveEpisodesOut(): void
    {
        $episodes = array_map(static fn(int $n): array => ['id' => $n, 'number' => (string) $n], range(1, AnimeUnityProvider::EPISODES_PER_PAGE));
        $page = sprintf('<html><body><video-player anime=\'{"id":1,"slug":"show"}\' episodes=\'%s\' episode=\'{"id":1}\'></video-player></body></html>', json_encode($episodes));

        self::assertTrue($this->provider($page)->listEpisodes('/anime/1-show/10')->partial);
    }

    public function testAPageWithoutThePlayerCannotBeRead(): void
    {
        $this->expectException(ScrapeParsingException::class);

        $this->provider('<html><body><div id="app"></div></body></html>')->listEpisodes('/anime/1-show/10');
    }

    private function provider(string $page = self::PAGE): AnimeUnityProvider
    {
        $client = new MockHttpClient(function (string $method, string $url) use ($page): MockResponse {
            $this->requested[] = $url;
            $html = $url === 'https://www.animeunity.so/anime/1-show/10' ? $page : '<html><body></body></html>';

            return new MockResponse($html, ['response_headers' => ['content-type' => 'text/html; charset=utf-8']]);
        });

        return new AnimeUnityProvider($client, '/^https:\/\/www\.animeunity\.so/', 'https://www.animeunity.so');
    }
}
