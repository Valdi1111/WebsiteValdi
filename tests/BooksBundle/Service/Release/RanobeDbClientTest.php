<?php

namespace App\Tests\BooksBundle\Service\Release;

use App\BooksBundle\Model\RanobeDbSeries;
use App\BooksBundle\Service\Release\RanobeDbClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;

/**
 * What is asked to RanobeDB, a second apart, and what is kept of its answers (cut down from real ones).
 */
class RanobeDbClientTest extends TestCase
{
    /** @var list<string> */
    private array $urls = [];

    /**
     * @param list<array<string, mixed>> $results
     */
    #[DataProvider('searches')]
    public function testTheSeriesOfAName(string $name, array $results, ?int $expected): void
    {
        $client = $this->client(new MockResponse(json_encode(['series' => $results], JSON_THROW_ON_ERROR)));

        $this->assertSame($expected, $client->findSeries($name));
    }

    public static function searches(): iterable
    {
        yield 'the start of a title, other apostrophes and no accents' => ['I’m the Évil Lord', [['id' => 1, 'title' => "I'm the Evil Lord of an Intergalactic Empire!"]], 1];
        yield 'the exact title before a longer one' => ['Goblin Slayer', [['id' => 1, 'title' => 'Goblin Slayer Side Story'], ['id' => 2, 'title' => 'Goblin Slayer']], 2];
        yield 'the first of two longer ones' => ['Arifureta', [['id' => 1, 'title' => 'Arifureta: From Commonplace'], ['id' => 2, 'title' => 'Arifureta Zero']], 1];
        yield 'the Japanese name' => ['Seishun Buta Yarou Series', [['id' => 3, 'title' => 'Rascal Does Not Dream', 'romaji' => null, 'romaji_orig' => 'Seishun Buta Yarou']], 3];
        yield 'only results of other series' => ['World End', [['id' => 4, 'title' => 'Re:ZERO -Starting Life in Another World-'], ['id' => 5, 'title' => 'The World Ending']], null];
        yield 'no result' => ['Blade Dance', [], null];
    }

    public function testANameWithoutLettersIsNotSearched(): void
    {
        $this->assertNull($this->client()->findSeries('…'));
        $this->assertSame([], $this->urls);
    }

    public function testTheMainVolumesInEveryLanguage(): void
    {
        $clock = new MockClock('2026-12-26 10:00:00');
        $client = $this->client(
            new MockResponse('{"series": []}'),
            new MockResponse(json_encode(['id' => 6547, 'books' => [
                ['title' => 'Vol. 2', 'book_type' => 'main', 'sort_order' => 2, 'c_release_dates' => ['ja' => 20170710, 'en' => 20190723]],
                ['title' => 'Vol. 1', 'book_type' => 'main', 'sort_order' => 1, 'c_release_dates' => ['ja' => 20170210, 'en' => 20190326]],
                ['title' => 'Alter. 1', 'book_type' => 'sub', 'sort_order' => 3, 'c_release_dates' => ['en' => 20240924]],
                ['title' => '第三巻', 'romaji' => 'Dai San Kan', 'book_type' => 'main', 'sort_order' => 4, 'c_release_dates' => ['ja' => 20171209]],
            ]], JSON_THROW_ON_ERROR)),
            $clock,
        );

        $client->findSeries('86 & more');
        $this->assertSame([
            ['title' => 'Vol. 1', 'latin' => null, 'place' => 1, 'date' => 20190326],
            ['title' => 'Vol. 2', 'latin' => null, 'place' => 2, 'date' => 20190723],
            ['title' => '第三巻', 'latin' => 'Dai San Kan', 'place' => 3, 'date' => null],
        ], $client->getSeries(6547)->volumes, 'The place does not count the book that is left out');

        $this->assertSame([
            'https://ranobedb.org/api/v0/series?q=86%20%26%20more&rl=en&limit=10',
            'https://ranobedb.org/api/v0/series/6547',
        ], $this->urls);
        $this->assertSame('10:00:01', $clock->now()->format('H:i:s'), 'A second between two requests, none before the first');
    }

    public function testASeries(): void
    {
        $series = $this->client(new MockResponse((string) file_get_contents(__DIR__ . '/../../Fixtures/ranobedb/series-677.json')))->getSeries(677);

        $this->assertEquals(new RanobeDbSeries(
            677,
            'Spice and Wolf',
            'Spice and Wolf',
            ['Spice and Wolf', '狼と香辛料', 'Ookami to Koushinryou', 'Sói và Gia Vị'],
            39115,
            [
                ['title' => 'Spice and Wolf, Vol. 1', 'latin' => null, 'place' => 1, 'date' => 20091215],
                ['title' => 'Spice and Wolf, Vol. 2', 'latin' => null, 'place' => 2, 'date' => 20100615],
                ['title' => '狼と香辛料XXV Spring LogVIII', 'latin' => 'Ookami to Koushinryou XXV Spring Log VIII', 'place' => 25, 'date' => null],
            ],
            null,
            [['id' => 6039, 'relation' => 'spin-off']],
        ), $series);
    }

    public function testASeriesWithoutMainVolumes(): void
    {
        $series = $this->client(new JsonMockResponse(['series' => ['id' => 1, 'lang' => 'en', 'title' => 'Saga: Short Stories', 'publication_status' => 'stalled', 'books' => [
            ['title' => 'Saga: Tales', 'book_type' => 'sub', 'sort_order' => 1, 'c_release_dates' => ['en' => 20240924]],
        ]]]))->getSeries(1);

        $this->assertSame([['Saga: Tales'], 'stalled'], [array_column($series->volumes, 'title'), $series->status]);
    }

    public function testASeriesWithoutAnEntryOnAnilist(): void
    {
        $series = $this->client(new JsonMockResponse(['series' => ['id' => 1, 'lang' => 'en', 'title' => 'Saga', 'aliases' => "The Saga\nSG", 'anilist_id' => null, 'titles' => [], 'books' => []]]))->getSeries(1);

        $this->assertSame([['Saga', 'The Saga', 'SG'], null], [$series->titles, $series->anilistId]);
    }

    /**
     * @return iterable<string, array{?string, ?string}> the title in Latin letters, the one for a shelf
     */
    public static function titlesThatAreNotInEnglish(): iterable
    {
        yield 'in Latin letters' => ['Monogatari', 'Monogatari'];
        yield 'only in the original ones' => [null, null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('titlesThatAreNotInEnglish')]
    public function testTheTitleOfASeriesThatIsNotInEnglish(?string $latin, ?string $expected): void
    {
        $series = $this->client(new JsonMockResponse(['series' => ['id' => 1, 'lang' => 'ja', 'title' => '物語', 'romaji' => $latin, 'books' => []]]))->getSeries(1);

        $this->assertSame([$expected, $expected ?? '物語', array_values(array_filter(['物語', $latin]))], [$series->title, $series->name, $series->titles]);
    }

    public function testTheSearchOfAnAdmin(): void
    {
        $client = $this->client(new JsonMockResponse(['series' => [
            ['id' => 677, 'lang' => 'en', 'title' => 'Spice and Wolf', 'title_orig' => '狼と香辛料', 'romaji_orig' => 'Ookami to Koushinryou', 'c_num_books' => 24, 'c_start_date' => 20060210, 'c_end_date' => 99999999, 'book' => ['image' => ['filename' => 'a1B2.jpg']]],
            ['id' => 1, 'lang' => 'ja', 'title' => '物語', 'title_orig' => '物語', 'romaji' => 'Monogatari', 'c_num_books' => 1, 'c_start_date' => 99999999, 'c_end_date' => 99999999, 'book' => null],
            ['id' => 2, 'lang' => 'en', 'title' => 'Saga', 'c_num_books' => 3, 'c_start_date' => 20100101, 'c_end_date' => 20120101, 'book' => null],
        ]]));

        $this->assertSame([
            ['id' => 677, 'title' => 'Spice and Wolf', 'native_title' => 'Ookami to Koushinryou', 'in_english' => true, 'status' => null, 'books_count' => 24, 'year' => 2006, 'cover_url' => 'https://images.ranobedb.org/a1B2.jpg', 'url' => 'https://ranobedb.org/series/677'],
            ['id' => 1, 'title' => 'Monogatari', 'native_title' => '物語', 'in_english' => false, 'status' => null, 'books_count' => 1, 'year' => null, 'cover_url' => null, 'url' => 'https://ranobedb.org/series/1'],
            ['id' => 2, 'title' => 'Saga', 'native_title' => null, 'in_english' => true, 'status' => 'completed', 'books_count' => 3, 'year' => 2010, 'cover_url' => null, 'url' => 'https://ranobedb.org/series/2'],
        ], $client->search('Spice & Wolf'));
        $this->assertSame(['https://ranobedb.org/api/v0/series?q=Spice%20%26%20Wolf&limit=10'], $this->urls, 'In every language');
    }

    public function testAnUnknownSeries(): void
    {
        $this->assertNull($this->client(new MockResponse('', ['http_code' => 404]))->getSeries(1));
    }

    public function testAnErrorOfTheSiteIsNotAnUnknownSeries(): void
    {
        $this->expectException(ServerExceptionInterface::class);
        $this->client(new MockResponse('', ['http_code' => 500]))->getSeries(1);
    }

    private function client(MockResponse|MockClock ...$answers): RanobeDbClient
    {
        $clock = new MockClock();
        $responses = [];
        foreach ($answers as $answer) {
            $answer instanceof MockClock ? $clock = $answer : $responses[] = $answer;
        }

        return new RanobeDbClient(new MockHttpClient(function (string $method, string $url) use (&$responses): MockResponse {
            $this->urls[] = $url;

            return array_shift($responses) ?? $this->fail('A request more than expected');
        }), $clock);
    }
}
