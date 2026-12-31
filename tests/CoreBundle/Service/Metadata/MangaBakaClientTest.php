<?php

namespace App\Tests\CoreBundle\Service\Metadata;

use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\MetadataVolume;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;

/**
 * What is asked to MangaBaka, a second apart, and what is kept of its answers. The fixtures are cut down from real ones,
 * with the rows of the other editions and languages.
 */
class MangaBakaClientTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../../Fixtures/mangabaka/';

    private const string IMAGE = 'https://cdn.mangabaka.org/plain/w{width}/abc.{format}';

    /** @var list<string> */
    private array $urls = [];

    /** @var list<?int> how many redirects each request may follow, null for the default */
    private array $redirects = [];

    public function testTheVolumesOfTheStandardEditionInEnglish(): void
    {
        $clock = new MockClock('2026-12-27 10:00:00');
        $client = $this->client(self::fixture('works-1.json'), self::fixture('works-2.json'), $clock);

        $this->assertSame([
            ['number' => 1.0, 'date' => '2003-09-02'],
            ['number' => 2.0, 'date' => '2003-12-16'],
            ['number' => 113.0, 'date' => '2026-11-10'],
            ['number' => 114.0, 'date' => '2027-03-02'],
        ], $client->getVolumes(377));
        $this->assertSame([
            'https://api.mangabaka.org/v1/series/377/works?limit=50&page=1',
            'https://api.mangabaka.org/v1/series/377/works?limit=50&page=2',
        ], $this->urls);
        $this->assertSame('10:00:01', $clock->now()->format('H:i:s'), 'A second between two requests, none before the first');
    }

    public function testTheOrderAndTheVolumesLeftOut(): void
    {
        $client = $this->client($this->works([
            self::work(['sequence_numeric' => 10]),
            self::work(['sequence_numeric' => 9.5]),
            self::work(['sequence_numeric' => 9]),
            self::work(['sequence_numeric' => 11, 'release_date' => null]),
            self::work(['sequence_numeric' => null]),
            self::work(['sequence_numeric' => 1, 'count_type' => 'extra']),
            self::work(['sequence_numeric' => 2, 'collections' => []]),
        ]));

        $this->assertSame([9.0, 9.5, 10.0], array_column($client->getVolumes(1), 'number'));
    }

    public function testASeriesWithoutVolumes(): void
    {
        $this->assertSame([], $this->client($this->works([]))->getVolumes(1));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}> the answer
     */
    public static function otherShapes(): iterable
    {
        yield 'no data' => [['works' => []]];
        yield 'no pagination' => [['data' => []]];
        $page = static fn (array $work): array => ['data' => [$work], 'pagination' => ['next' => null]];
        foreach (['sequence_numeric', 'release_date', 'count_type', 'collections'] as $field) {
            yield "a row without $field" => [$page(array_diff_key(self::work(), [$field => true]))];
        }
        yield 'a number that is none' => [$page(self::work(['sequence_numeric' => 'one']))];
        yield 'a date that is no text' => [$page(self::work(['release_date' => ['year' => 2026]]))];
        yield 'a language in another place' => [$page(self::work(['collections' => [['language' => 'en', 'type' => 'volume', 'edition' => null]]]))];
        yield 'no edition' => [$page(self::work(['collections' => [['language' => ['iso' => 'en'], 'type' => 'volume']]]))];
    }

    /**
     * @param array<string, mixed> $answer
     */
    #[DataProvider('otherShapes')]
    public function testAnotherShapeIsAnError(array $answer): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->client(new JsonMockResponse($answer))->getVolumes(1);
    }

    public function testAnErrorOfTheSiteIsNotASeriesWithoutVolumes(): void
    {
        $this->expectException(ServerExceptionInterface::class);
        $this->client(...array_map(static fn (): MockResponse => new MockResponse('', ['http_code' => 500]), range(0, 3)))->getVolumes(1);
    }

    public function testWhatIsSaidOfAVolume(): void
    {
        $volumes = $this->client(self::fixture('works-3397.json'))->getWorks(3397);

        $this->assertEquals([
            new MetadataVolume(1.0, '2021-03-02', 'Known as the Weakest Hunter of All Mankind, E-rank hunter Ji', '9781975319434'),
            new MetadataVolume(2.0, '2021-07-20', 'Ever since he woke up in the hospital, Jinwoo’s been thrown', '9781975319458'),
        ], $volumes, 'The ISBN of the paper volume, which comes first');
        $this->assertSame([['number' => 1.0, 'date' => '2021-03-02'], ['number' => 2.0, 'date' => '2021-07-20']], MangaBakaClient::releases($volumes));
    }

    public function testAnAnnouncedVolumeWithoutADate(): void
    {
        $volumes = $this->client($this->works([self::work(['release_date' => null])]))->getWorks(1);

        $this->assertEquals([new MetadataVolume(1.0)], $volumes);
        $this->assertSame([], MangaBakaClient::releases($volumes));
    }

    public function testASearch(): void
    {
        $answer = json_decode((string) file_get_contents(self::FIXTURES . 'search.json'), true, flags: JSON_THROW_ON_ERROR);
        $answer['data'][] = ['type' => 'novel'] + $answer['data'][0];
        $answer['data'][] = ['state' => 'merged'] + $answer['data'][0];
        $clock = new MockClock('2026-12-28 10:00:00');
        $client = $this->client(new JsonMockResponse($answer), $this->works([]), $clock);

        $this->assertSame([3397, 1252], array_column($client->search('Solo Leveling'), 'id'));
        $client->getWorks(3397);
        $this->assertSame('https://api.mangabaka.org/v1/series/search?q=Solo%20Leveling&type_not=novel&limit=10', $this->urls[0], 'It ignores "type_not[]="');
        $this->assertSame('10:00:02', $clock->now()->format('H:i:s'), 'It allows fewer searches than other requests');
    }

    public function testASearchAmongTheNovels(): void
    {
        $answer = json_decode((string) file_get_contents(self::FIXTURES . 'search-novel.json'), true, flags: JSON_THROW_ON_ERROR);
        $answer['data'][] = ['type' => 'manga'] + $answer['data'][0];

        $this->assertSame([84752, 85198], array_column($this->client(new JsonMockResponse($answer))->search('Spice and Wolf', true), 'id'));
        $this->assertSame('https://api.mangabaka.org/v1/series/search?q=Spice%20and%20Wolf&type=novel&limit=10', $this->urls[0]);
    }

    public function testTheNovelsOfAnEntryOfAnilist(): void
    {
        $answer = json_decode((string) file_get_contents(self::FIXTURES . 'source-anilist.json'), true, flags: JSON_THROW_ON_ERROR);
        $answer['data']['series'][] = ['id' => 1, 'type' => 'manga'] + $answer['data']['series'][0];
        $answer['data']['series'][] = ['id' => 2, 'state' => 'merged'] + $answer['data']['series'][0];
        $client = $this->client(new JsonMockResponse($answer), new JsonMockResponse(['status' => 404, 'message' => 'NOT_FOUND'], ['http_code' => 404]), new JsonMockResponse(['data' => []]));

        $this->assertSame([84752], $client->findByAnilist(39115));
        $this->assertSame([], $client->findByAnilist(1), 'It does not know it');
        $this->assertSame('https://api.mangabaka.org/v1/source/anilist/39115', $this->urls[0]);

        $this->expectException(\UnexpectedValueException::class);
        $client->findByAnilist(2);
    }

    public function testASeriesThatWasMergedIsTheOtherOne(): void
    {
        $merged = new JsonMockResponse(['data' => ['id' => 7, 'state' => 'merged', 'merged_with' => 1995]]);

        $this->assertSame(1995, $this->client($merged, self::fixture('series-1995.json'))->getSeries(7)->id);
        $this->assertSame(['https://api.mangabaka.org/v1/series/7', 'https://api.mangabaka.org/v1/series/1995'], $this->urls);
    }

    public function testSeriesMergedInACircle(): void
    {
        $merged = array_fill(0, 4, new JsonMockResponse(['data' => ['id' => 7, 'state' => 'merged', 'merged_with' => 7]]));

        $this->expectException(\UnexpectedValueException::class);

        $this->client(...array_map(static fn (MockResponse $answer): MockResponse => clone $answer, $merged))->getSeries(7);
    }

    public function testASeriesThatIsNotThere(): void
    {
        $client = $this->client(new MockResponse('', ['http_code' => 404]), new JsonMockResponse(['data' => ['id' => 7, 'state' => 'deleted']]));

        $this->assertNull($client->getSeries(7));
        $this->assertNull($client->getSeries(7));
    }

    public function testTheCovers(): void
    {
        $covers = $this->client(self::fixture('images-3397.json'))->getCovers(3397, ['en', 'ko']);

        $this->assertSame(['https://api.mangabaka.org/v1/series/3397/images?type=volume&language=en&language=ko&limit=50&page=1'], $this->urls);
        $this->assertSame([[1.0, 'en'], [1.0, 'ko'], [2.0, 'en'], [2.0, 'ko']], array_map(static fn (array $cover): array => [$cover['number'], $cover['language']], $covers));
        $this->assertSame([58617, '1'], [$covers[0]['id'], $covers[0]['index']]);
    }

    public function testTheCoversOfALongSeriesStopAtSomePoint(): void
    {
        $page = new JsonMockResponse(['data' => [], 'pagination' => ['next' => 'https://api.mangabaka.org/more']]);

        $this->client(...array_map(static fn (): MockResponse => clone $page, range(1, 5)))->getCovers(377, ['en']);

        $this->assertCount(5, $this->urls);
    }

    public function testAnImage(): void
    {
        $client = $this->client(new MockResponse(['im', 'age']));

        $this->assertSame('image', $client->download(self::IMAGE));
        $this->assertSame(['https://cdn.mangabaka.org/plain/w720/abc.jpg'], $this->urls);
    }

    public function testAnImageThatIsSomewhereElseIsNotFollowed(): void
    {
        $client = $this->client(new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => 'https://mangabaka.org/other.jpg']]));

        try {
            $client->download(self::IMAGE);
            $this->fail();
        } catch (RedirectionExceptionInterface) {
            $this->assertSame([0], $this->redirects);
            $this->assertCount(1, $this->urls);
        }
    }

    public function testTheSizeOfAnImage(): void
    {
        $megabyte = str_repeat('a', 1024 * 1024);
        $client = $this->client(new MockResponse(array_fill(0, 10, $megabyte)), new MockResponse([...array_fill(0, 10, $megabyte), 'a']));

        $this->assertSame(10 * 1024 * 1024, strlen($client->download(self::IMAGE)));

        $this->expectException(MetadataException::class);
        $this->expectExceptionMessage('The image of MangaBaka is larger than 10 MB.');
        $client->download(self::IMAGE);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function failures(): iterable
    {
        yield 'too many requests' => [new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '0']])];
        yield 'an error' => [new MockResponse('', ['http_code' => 503, 'response_headers' => ['retry-after' => '0']])];
        yield 'unreachable' => [new MockResponse('', ['error' => 'Host unreachable'])];
    }

    /**
     * An admin waits for a page, and each one that waits keeps a PHP-FPM process busy.
     */
    #[DataProvider('failures')]
    public function testAPageDoesNotTryAgain(MockResponse $failure): void
    {
        foreach ([static fn (MangaBakaClient $client): array => $client->getWorks(1), static fn (MangaBakaClient $client): string => $client->download(self::IMAGE)] as $request) {
            $this->urls = [];
            $requests = new RequestStack([new Request()]);

            try {
                $request($this->client(clone $failure, clone $failure, $requests));
                $this->fail();
            } catch (ExceptionInterface) {
                $this->assertCount(1, $this->urls);
            }
        }
    }

    public function testTheWorkerTriesAgain(): void
    {
        $failure = new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '0']]);

        $this->assertSame([], $this->client($failure, clone $failure, $this->works([]))->getWorks(1));
        $this->assertCount(3, $this->urls);
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private static function work(array $changes = []): array
    {
        return $changes + [
            'sequence_numeric' => 1,
            'release_date' => '2020-01-01',
            'count_type' => 'main',
            'collections' => [['language' => ['iso' => 'en'], 'type' => 'volume', 'edition' => ['name' => 'Standard Edition']]],
        ];
    }

    /**
     * @param list<array<string, mixed>> $works
     */
    private function works(array $works): MockResponse
    {
        return new JsonMockResponse(['data' => $works, 'pagination' => ['next' => null]]);
    }

    private static function fixture(string $name): MockResponse
    {
        return new MockResponse((string) file_get_contents(self::FIXTURES . $name));
    }

    /**
     * As the configured one: it tries again.
     *
     * @param RequestStack|MockResponse|MockClock ...$arguments the answers, the clock, and the requests of a page
     */
    private function client(RequestStack|MockResponse|MockClock ...$arguments): MangaBakaClient
    {
        $clock = new MockClock();
        $requests = new RequestStack();
        $responses = [];
        foreach ($arguments as $argument) {
            match (true) {
                $argument instanceof MockClock => $clock = $argument,
                $argument instanceof RequestStack => $requests = $argument,
                default => $responses[] = $argument,
            };
        }
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->urls[] = $url;
            $this->redirects[] = $options['max_redirects'] ?? null;

            return array_shift($responses) ?? $this->fail('A request more than expected');
        }, 'https://api.mangabaka.org');

        return new MangaBakaClient(new RetryableHttpClient($httpClient, new GenericRetryStrategy(delayMs: 0)), $clock, $requests);
    }
}
