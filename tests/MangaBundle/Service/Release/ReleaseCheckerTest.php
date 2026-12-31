<?php

namespace App\Tests\MangaBundle\Service\Release;

use App\CoreBundle\Service\Metadata\MangaBakaClient;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Repository\SeriesRepository;
use App\MangaBundle\Service\Release\ReleaseChecker;
use App\MangaBundle\Service\Release\ReleaseCheckProgress;
use App\Tests\MangaBundle\MangaFixture;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * A check of the series of the libraries: the ones not matched with MangaBaka or with an error listed, what they had kept
 * after an error, and a site that cannot be reached asked only once.
 */
class ReleaseCheckerTest extends TestCase
{
    private const array OLD = [['number' => 1.0, 'date' => '2019-01-01']];

    /** @var array<int, Series> by id */
    private array $series = [];

    /** @var list<string> */
    private array $urls = [];

    private ReleaseCheckProgress $progress;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->progress = new ReleaseCheckProgress(new ArrayAdapter());
        $this->clock = new MockClock('2026-12-27 05:30');
    }

    public function testEverySeries(): void
    {
        $matched = $this->addSeries(1, 1995);
        $broken = $this->addSeries(2, 7)->setReleases(7, self::OLD, new \DateTimeImmutable('2026-12-01'));
        $notMatched = $this->addSeries(3);
        $empty = $this->addSeries(4, 8);
        $queued = $this->progress->queue();

        $check = $this->checker([
            self::volumes([1, '2021-11-09'], [2, '2022-01-11']),
            new MockResponse('', ['http_code' => 500]),
            self::volumes(),
        ])->check();

        $this->assertSame([1995, [['number' => 1.0, 'date' => '2021-11-09'], ['number' => 2.0, 'date' => '2022-01-11']]], [$matched->getMangabakaId(), $matched->getReleases()]);
        $this->assertSame('2026-12-27 05:30', $matched->getReleasesChecked()->format('Y-m-d H:i'));
        $this->assertSame([7, self::OLD, '2026-12-01'], [$broken->getMangabakaId(), $broken->getReleases(), $broken->getReleasesChecked()->format('Y-m-d')], 'Tried again the next night');
        $this->assertNull($notMatched->getReleasesChecked());
        $this->assertSame([8, []], [$empty->getMangabakaId(), $empty->getReleases()], 'No volume in English');
        $this->assertNotNull($empty->getReleasesChecked(), 'The page tells that it was looked for');
        $this->assertSame([1995, 7, 8], array_map(static fn (string $url): int => (int) explode('/', $url)[5], $this->urls));

        $this->assertEquals([
            'id' => $queued['id'],
            'status' => 'completed',
            'total' => 4,
            'processed' => 4,
            'unlinked' => [['id' => 3, 'library_id' => 1, 'title' => 'Series 3']],
            'errors' => [['id' => 2, 'library_id' => 1, 'title' => 'Series 2']],
            'error' => null,
        ], array_diff_key($check, ['queued_at' => 0, 'started_at' => 0, 'ended_at' => 0]), 'The check that was waiting goes on');
        $this->assertSame($check, $this->progress->get());
    }

    public function testASeriesIsReadAgainTheNextNight(): void
    {
        $series = $this->addSeries(1, 7)->setReleases(7, self::OLD, $this->clock->now()->modify('-1 day'));

        $this->checker([self::volumes([1, '2019-01-01'], [2, '2026-12-27'])])->check();

        $this->assertSame([...self::OLD, ['number' => 2.0, 'date' => '2026-12-27']], $series->getReleases());
    }

    /**
     * @return iterable<string, array{MockResponse}> the answer about the volumes
     */
    public static function uselessAnswers(): iterable
    {
        yield 'no volume any more' => [self::volumes()];
        yield 'another shape' => [new JsonMockResponse(['data' => [['number' => 1]], 'pagination' => ['next' => null]])];
        yield 'not JSON' => [new MockResponse('<html>')];
    }

    #[DataProvider('uselessAnswers')]
    public function testTheOldVolumesStay(MockResponse $answer): void
    {
        $checked = new \DateTimeImmutable('2026-12-01');
        $series = $this->addSeries(1, 7)->setReleases(7, self::OLD, $checked);

        $check = $this->checker([$answer])->check();

        $this->assertSame([7, self::OLD, $checked], [$series->getMangabakaId(), $series->getReleases(), $series->getReleasesChecked()]);
        $this->assertSame([['id' => 1, 'library_id' => 1, 'title' => 'Series 1']], $check['errors']);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function stops(): iterable
    {
        yield 'unreachable' => [new MockResponse('', ['error' => 'Host unreachable'])];
        yield 'too many requests, also after the retries of the client' => [new MockResponse('', ['http_code' => 429])];
    }

    #[DataProvider('stops')]
    public function testItIsNotAskedAgain(MockResponse $answer): void
    {
        $this->addSeries(1, 1);
        $this->addSeries(2, 2);

        $check = $this->checker([$answer])->check();

        $this->assertCount(1, $this->urls);
        $this->assertSame(['failed', 0, 'MangaBaka cannot be reached: try again later.'], [$check['status'], $check['processed'], $check['error']]);
        $this->assertFalse($this->progress->isActive(), 'Another one can start');
    }

    private function addSeries(int $id, ?int $mangabakaId = null): Series
    {
        $series = new Series(MangaFixture::library(), "Series $id");
        new \ReflectionProperty($series, 'id')->setValue($series, $id);
        new \ReflectionProperty($series, 'mangabakaId')->setValue($series, $mangabakaId);

        return $this->series[$id] = $series;
    }

    /**
     * @param array{int, string} ...$volumes number and date
     */
    private static function volumes(array ...$volumes): MockResponse
    {
        return new JsonMockResponse([
            'data' => array_map(static fn (array $volume): array => [
                'sequence_numeric' => $volume[0],
                'release_date' => $volume[1],
                'count_type' => 'main',
                'collections' => [['language' => ['iso' => 'en'], 'type' => 'volume', 'edition' => ['name' => 'Standard Edition']]],
            ], $volumes),
            'pagination' => ['next' => null],
        ]);
    }

    /**
     * @param list<MockResponse> $answers
     */
    private function checker(array $answers): ReleaseChecker
    {
        $seriesRepository = $this->createStub(SeriesRepository::class);
        $seriesRepository->method('findIdsWithVolumes')->willReturnCallback(fn (): array => array_keys($this->series));
        $seriesRepository->method('find')->willReturnCallback(fn (int $id): ?Series => $this->series[$id]);
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$answers): MockResponse {
            $this->urls[] = $url;

            return array_shift($answers) ?? $this->fail('A request more than expected');
        }, 'https://api.mangabaka.org');

        return new ReleaseChecker($seriesRepository, new MangaBakaClient($httpClient, new MockClock(), new RequestStack()), $this->progress, $this->createStub(EntityManagerInterface::class), $this->clock);
    }
}
