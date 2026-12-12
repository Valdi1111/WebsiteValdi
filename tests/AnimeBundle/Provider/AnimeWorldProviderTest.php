<?php

namespace App\Tests\AnimeBundle\Provider;

use App\AnimeBundle\Exception\ScrapeParsingException;
use App\AnimeBundle\Service\Provider\AnimeWorldProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * The download link and file name of an AnimeWorld episode, from the URL the node service extracts from the player.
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
