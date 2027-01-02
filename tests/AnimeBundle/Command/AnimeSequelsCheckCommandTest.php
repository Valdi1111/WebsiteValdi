<?php

namespace App\Tests\AnimeBundle\Command;

use App\AnimeBundle\Command\AnimeSequelsCheckCommand;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\ListAnimeSequelsRepository;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\AnimeTrackerLocator;
use App\AnimeBundle\Service\Tracker\AniListTracker;
use App\AnimeBundle\Service\Tracker\AnimeTrackerInterface;
use App\AnimeBundle\Service\Tracker\MyAnimeListTracker;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * anime:sequels:check: which anime it reads and how fast, what it saves, and what an error stops. The answers of the
 * trackers are recorded ones.
 */
class AnimeSequelsCheckCommandTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../Fixtures/tracker/';

    private const string START = '2026-12-31 01:00:00';

    /** @var list<array{string, int}> the tracker and the limit of each search for the anime to read */
    private array $searches = [];

    /** @var list<array{string, int, ?list<array<string, mixed>>, string}> tracker, anime, sequels, time */
    private array $saved = [];

    /** @var list<string> */
    private array $requests = [];

    public function testOnlyTheSequelsAreKeptInEveryFormat(): void
    {
        $tester = $this->tester([34599], [self::recorded('mal-34599')]);

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        // The answer also has two summaries
        self::assertSame([['myanimelist', 34599, [[
            'id' => 36862,
            'title' => 'Made in Abyss Movie 3: Fukaki Tamashii no Reimei',
            'format' => 'movie',
            'start_date' => '2020-01-17',
            'url' => 'https://myanimelist.net/anime/36862',
        ]], self::START]], $this->saved);
        self::assertStringContainsString('1 of 1 anime read on myanimelist, 0 error(s).', $tester->getDisplay());
    }

    public function testTheMainTrackerIsReadAPartAtATime(): void
    {
        $this->tester([], [])->execute([]);
        $this->tester([], [], 'anilist')->execute(['--limit' => 2000]);

        self::assertSame([['myanimelist', 160], ['anilist', 2000]], $this->searches);
    }

    public function testEachAnimeIsSavedBeforeTheNextRequest(): void
    {
        $this->tester([1, 2, 3], array_fill(0, 3, self::recorded('mal-34599')))->execute([]);

        self::assertSame([1, 2, 3], array_column($this->saved, 1));
        self::assertSame(['2026-12-31 01:00:00', '2026-12-31 01:00:01', '2026-12-31 01:00:02'], array_column($this->saved, 3));
    }

    public function testAniListIsReadMoreSlowly(): void
    {
        $this->tester([97986, 100643], [self::recorded('anilist-97986'), self::recorded('anilist-100643')], 'anilist')->execute([]);

        self::assertSame(['2026-12-31 01:00:00', '2026-12-31 01:00:02'], array_column($this->saved, 3));
        self::assertSame([100643], array_column($this->saved[0][2], 'id'));
    }

    public function testAnErrorOnOneAnimeDoesNotStopTheOthers(): void
    {
        $tester = $this->tester([1, 2, 3, 4, 5], [
            new MockResponse('', ['http_code' => 404]),
            new MockResponse('not JSON'),
            self::recorded('mal-34599'),
            new MockResponse('', ['http_code' => 500]),
            self::recorded('mal-34599'),
        ]);

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        // The ones that could not be read go to the end of the line, or they would be the first ones every night
        self::assertSame([[1, false], [2, false], [3, true], [4, false], [5, true]], array_map(static fn(array $saved): array => [$saved[1], $saved[2] !== null], $this->saved));
        self::assertStringContainsString('MyAnimeList anime 1 could not be read: HTTP 404', $tester->getDisplay());
        self::assertStringContainsString('2 of 5 anime read on myanimelist, 3 error(s).', $tester->getDisplay());
    }

    public function testATimeoutOnOneAnimeDoesNotStopTheOthers(): void
    {
        $timeout = new MockResponse((static function (): \Generator {
            // An empty chunk is an idle timeout
            yield '';
        })());
        $tester = $this->tester([1, 2, 3], [self::recorded('mal-34599'), $timeout, self::recorded('mal-34599')]);

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        self::assertSame([[1, false], [2, true], [3, false]], array_map(static fn(array $saved): array => [$saved[1], $saved[2] === null], $this->saved));
        self::assertStringContainsString('MyAnimeList anime 2 could not be read: Idle timeout reached', $tester->getDisplay());
        self::assertStringContainsString('2 of 3 anime read on myanimelist, 1 error(s).', $tester->getDisplay());
    }

    public function testATrackerThatDoesNotAnswerStopsTheCheck(): void
    {
        $tester = $this->tester(range(1, 9), array_map(static fn(): MockResponse => new MockResponse('', ['error' => 'Connection refused']), range(1, 9)));

        self::assertSame(Command::FAILURE, $tester->execute([]));

        self::assertCount(3, $this->requests);
        self::assertStringContainsString('Stopped: 0 of 9 anime read on myanimelist, 3 error(s).', $tester->getDisplay());
    }

    public function testATrackerThatRefusesEveryRequestStopsTheCheck(): void
    {
        $tester = $this->tester(range(1, 9), array_map(static fn(): MockResponse => new MockResponse('', ['http_code' => 429]), range(1, 9)));

        self::assertSame(Command::FAILURE, $tester->execute([]));

        self::assertCount(3, $this->requests);
    }

    public function testItRunsAtNightOnTheSharedWorker(): void
    {
        $tasks = (new \ReflectionClass(AnimeSequelsCheckCommand::class))->getAttributes(AsCronTask::class);

        self::assertCount(1, $tasks);
        self::assertSame('0 1 * * *', $tasks[0]->newInstance()->expression);
        self::assertSame('operations_async', $tasks[0]->newInstance()->transports);
    }

    private static function recorded(string $name): MockResponse
    {
        return MockResponse::fromFile(self::FIXTURES . $name . '.json');
    }

    /**
     * @param list<int>          $ids     the anime to read
     * @param list<MockResponse> $answers
     */
    private function tester(array $ids, array $answers, string $mainTracker = 'myanimelist'): CommandTester
    {
        $clock = new MockClock(self::START);
        $settings = $this->createStub(AnimeSettings::class);
        $settings->method('mainTracker')->willReturn($mainTracker);
        $repository = $this->createStub(ListAnimeSequelsRepository::class);
        $repository->method('findNextToRead')->willReturnCallback(function (string $tracker, int $limit) use ($ids): array {
            $this->searches[] = [$tracker, $limit];

            return $ids;
        });
        $repository->method('save')->willReturnCallback(function (string $tracker, int $id, ?array $sequels, \DateTimeImmutable $at): void {
            $this->saved[] = [$tracker, $id, $sequels, $at->format('Y-m-d H:i:s')];
        });
        $client = new MockHttpClient(function (string $method, string $url) use (&$answers): MockResponse {
            $this->requests[] = $url;

            return array_shift($answers);
        }, 'https://tracker.example');
        $tracker = fn(string $class): \Closure => fn(): AnimeTrackerInterface => new $class(new NullLogger(), $this->createStub(EntityManagerInterface::class),
            $this->createStub(ListAnimeRepository::class), $client, $this->createStub(DenormalizerInterface::class), $this->createStub(ObjectMapperInterface::class), $settings);

        return new CommandTester(new AnimeSequelsCheckCommand(
            new AnimeTrackerLocator(new ServiceLocator(['myanimelist' => $tracker(MyAnimeListTracker::class), 'anilist' => $tracker(AniListTracker::class)])),
            $settings,
            $repository,
            $clock,
        ));
    }
}
