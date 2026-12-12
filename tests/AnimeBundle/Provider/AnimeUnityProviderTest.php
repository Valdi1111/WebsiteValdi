<?php

namespace App\Tests\AnimeBundle\Provider;

use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Model\ScrapedEpisode;
use App\AnimeBundle\Service\Provider\AnimeUnityProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The episodes of an AnimeUnity anime page: every episode of the page, or only a choice of them, whose links are the
 * only ones resolved.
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

    private function provider(): AnimeUnityProvider
    {
        $client = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->requested[] = $url;
            $html = $url === 'https://www.animeunity.so/anime/1-show/10' ? self::PAGE : '<html><body></body></html>';

            return new MockResponse($html, ['response_headers' => ['content-type' => 'text/html; charset=utf-8']]);
        });

        return new AnimeUnityProvider($client, '/^https:\/\/www\.animeunity\.so/', 'https://www.animeunity.so');
    }
}
