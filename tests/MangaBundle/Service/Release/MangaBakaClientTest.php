<?php

namespace App\Tests\MangaBundle\Service\Release;

use App\MangaBundle\Service\Release\MangaBakaClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;

/**
 * What is asked to MangaBaka, a second apart, and what is kept of its answers. The fixtures are cut down from real ones,
 * with the rows of the other editions and languages.
 */
class MangaBakaClientTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../../Fixtures/mangabaka/';

    /** @var list<string> */
    private array $urls = [];

    public function testTheSeriesOfAnEntry(): void
    {
        $client = $this->client(self::fixture('source-anilist-105398.json'), self::fixture('source-anilist-105398.json'));

        $this->assertSame(3397, $client->findSeries('anilist', 105398));
        $this->assertSame(3397, $client->findSeries('myanimelist', 121496));
        $this->assertSame(['https://api.mangabaka.org/v1/source/anilist/105398', 'https://api.mangabaka.org/v1/source/my-anime-list/121496'], $this->urls);
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, ?int}>
     */
    public static function series(): iterable
    {
        yield 'none' => [[], null];
        yield 'merged into another' => [[['id' => 1, 'state' => 'merged', 'merged_with' => 2]], 2];
        yield 'the active one' => [[['id' => 1, 'state' => 'merged', 'merged_with' => 2], ['id' => 3, 'state' => 'active', 'merged_with' => null]], 3];
    }

    /**
     * @param list<array<string, mixed>> $series
     */
    #[DataProvider('series')]
    public function testTheStatesOfASeries(array $series, ?int $expected): void
    {
        $this->assertSame($expected, $this->client(new JsonMockResponse(['data' => ['series' => $series]]))->findSeries('anilist', 1));
    }

    public function testAnUnknownEntry(): void
    {
        $this->assertNull($this->client(new JsonMockResponse(['status' => 404, 'message' => 'NOT_FOUND'], ['http_code' => 404]))->findSeries('anilist', 1));
    }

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

    public function testAnErrorOfTheSiteIsNotAnUnknownSeries(): void
    {
        $this->expectException(ServerExceptionInterface::class);
        $this->client(new MockResponse('', ['http_code' => 500]))->findSeries('anilist', 1);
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

    private function client(MockResponse|MockClock ...$answers): MangaBakaClient
    {
        $clock = new MockClock();
        $responses = [];
        foreach ($answers as $answer) {
            $answer instanceof MockClock ? $clock = $answer : $responses[] = $answer;
        }

        return new MangaBakaClient(new MockHttpClient(function (string $method, string $url) use (&$responses): MockResponse {
            $this->urls[] = $url;

            return array_shift($responses) ?? $this->fail('A request more than expected');
        }, 'https://api.mangabaka.org'), $clock);
    }
}
