<?php

namespace App\Tests\AnimeBundle\Command;

use App\AnimeBundle\Command\AnimeCacheRefreshCommand;
use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Exception\CacheRefreshException;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\AnimeTrackerLocator;
use App\AnimeBundle\Service\Tracker\AniListTracker;
use App\AnimeBundle\Service\Tracker\AnimeTrackerInterface;
use App\AnimeBundle\Service\Tracker\ListRefreshProgress;
use App\AnimeBundle\Service\Tracker\MyAnimeListTracker;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityLog;
use App\CoreBundle\Service\Activity\ActivityPublisher;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\EntityManagerClosed;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * anime:cache-refresh: which trackers it refreshes, whose lists they read, and what the panel in the header says of it.
 */
class AnimeCacheRefreshCommandTest extends TestCase
{
    /** @var array<string, string> trackers whose anime list was refreshed, with what the panel said meanwhile */
    private array $refreshed = [];

    /** @var list<string> "URL body" of the requests to the trackers */
    private array $requests = [];

    private ActivityLog $log;

    /**
     * @return iterable<string, array{0: array<string, string>, 1: list<string>}>
     */
    public static function trackerProvider(): iterable
    {
        yield 'main tracker, as every night' => [['--tracker' => 'main'], ['anilist']];
        yield 'one tracker' => [['--tracker' => 'myanimelist'], ['myanimelist']];
        yield 'no option' => [[], ['myanimelist', 'anilist']];
    }

    /**
     * @param array<string, string> $options
     * @param list<string>          $expected
     */
    #[DataProvider('trackerProvider')]
    public function testRefreshesTheTrackerOfTheOption(array $options, array $expected): void
    {
        $tester = $this->command(static fn(): array => []);
        $tester->execute($options);

        $tester->assertCommandIsSuccessful();
        self::assertSame(array_fill_keys($expected, 'running'), $this->refreshed);
        self::assertEqualsCanonicalizing(array_map(static fn(string $name): string => "anime.list_refresh.$name", $expected), array_column($this->activities(), 'key'));
    }

    public function testThePanelSaysHowEachRefreshEnded(): void
    {
        $tester = $this->command(fn(string $name): array => $name === 'myanimelist'
            ? throw new CacheRefreshException('MyAnimeList', new \RuntimeException('MyAnimeList answered with the error 503.'))
            : [new ListAnime(), new ListAnime()]);

        self::assertSame(Command::FAILURE, $tester->execute([]));

        self::assertSame(['myanimelist', 'anilist'], array_keys($this->refreshed), 'The one that failed does not stop the other');
        $rows = array_column($this->activities(), null, 'key');
        $shown = array_flip(['title', 'link', 'status', 'total', 'error', 'result']);
        self::assertEquals([
            'title' => 'Refresh of the MyAnimeList list', 'link' => '/list-anime', 'status' => 'failed', 'total' => null, 'error' => 'MyAnimeList answered with the error 503.', 'result' => null,
        ], array_intersect_key($rows['anime.list_refresh.myanimelist'], $shown));
        self::assertEquals([
            'title' => 'Refresh of the AniList list', 'link' => '/list-anime', 'status' => 'completed', 'total' => null, 'error' => null, 'result' => '2 anime',
        ], array_intersect_key($rows['anime.list_refresh.anilist'], $shown));
    }

    public function testAnErrorThatIsNotOfTheTrackerStaysInTheLog(): void
    {
        $this->command(static fn(): array => throw new \LogicException('SQLSTATE[HY000]'))->execute(['--tracker' => 'anilist']);

        self::assertSame(['The list could not be saved: the reason is in the log.'], array_column($this->activities(), 'error'));
    }

    public function testAListThatCouldNotBeSavedDoesNotStopTheNextTracker(): void
    {
        // A transaction that fails closes the entity manager, which is the same one for every tracker
        $open = true;
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->expects(self::once())->method('resetManager')->willReturnCallback(function () use (&$open): EntityManagerInterface {
            $open = true;

            return $this->createStub(EntityManagerInterface::class);
        });

        $this->command(static function (string $name) use (&$open): array {
            if (!$open) {
                throw EntityManagerClosed::create();
            }
            $open = $name !== 'myanimelist';

            return $open ? [new ListAnime()] : throw new \RuntimeException('Deadlock found when trying to get lock');
        }, $registry)->execute([]);

        self::assertEquals(
            ['anime.list_refresh.myanimelist' => 'failed', 'anime.list_refresh.anilist' => 'completed'],
            array_column($this->activities(), 'status', 'key'),
        );
    }

    /**
     * @return iterable<string, array{0: class-string<AnimeTrackerInterface>, 1: MockResponse, 2: string}>
     */
    public static function failedAnswers(): iterable
    {
        yield 'a wrong user name' => [MyAnimeListTracker::class, new MockResponse('', ['http_code' => 404]), 'MyAnimeList has no list of the user "me": check the user name in the Settings page.'];
        yield 'a wrong user name on AniList' => [AniListTracker::class, new MockResponse('', ['http_code' => 404]), 'AniList has no list of the user "me": check the user name in the Settings page.'];
        yield 'an error of the tracker' => [AniListTracker::class, new MockResponse('', ['http_code' => 503]), 'AniList answered with the error 503.'];
        yield 'no answer' => [MyAnimeListTracker::class, new MockResponse('', ['error' => 'Connection timed out']), 'MyAnimeList does not answer: try again later.'];
    }

    /**
     * @param class-string<AnimeTrackerInterface> $class
     */
    #[DataProvider('failedAnswers')]
    public function testWhyAListCouldNotBeRead(string $class, MockResponse $answer, string $message): void
    {
        $settings = $this->createStub(AnimeSettings::class);
        $settings->method('trackerUser')->willReturn('me');

        $this->expectExceptionObject(new CacheRefreshException('', new \RuntimeException($message)));
        $this->tracker($class, $settings, $answer)->refreshAnimeCache();
    }

    public function testTheTrackersReadTheListsOfTheUserOfTheSettings(): void
    {
        $settings = $this->createStub(AnimeSettings::class);
        $settings->method('trackerUser')->willReturnCallback(static fn(string $tracker): string => "user of $tracker");

        $this->tracker(MyAnimeListTracker::class, $settings)->refreshAnimeCache();
        $this->tracker(AniListTracker::class, $settings)->refreshAnimeCache();

        self::assertStringContainsString('/v2/users/user%20of%20myanimelist/animelist?', $this->requests[0]);
        self::assertStringContainsString('"variables":{"userName":"user of anilist"}', $this->requests[1]);
    }

    public function testWithoutAUserNameNoRequestIsMade(): void
    {
        foreach ([MyAnimeListTracker::class, AniListTracker::class] as $class) {
            try {
                $this->tracker($class, $this->createStub(AnimeSettings::class))->refreshAnimeCache();
                self::fail('There is no list to read.');
            } catch (CacheRefreshException $e) {
                self::assertStringContainsString('user name: set it in the Settings page', $e->getMessage());
            }
        }
        self::assertSame([], $this->requests);
    }

    /**
     * @param \Closure(string): list<ListAnime> $refresh what the tracker with this name does
     */
    private function command(\Closure $refresh, ?ManagerRegistry $registry = null): CommandTester
    {
        $settings = $this->createStub(AnimeSettings::class);
        $settings->method('mainTracker')->willReturn('anilist');
        $trackers = [];
        foreach (['myanimelist', 'anilist'] as $name) {
            $tracker = $this->createStub(AnimeTrackerInterface::class);
            $tracker->method('refreshAnimeCache')->willReturnCallback(function () use ($name, $refresh): array {
                $this->refreshed[$name] = array_column($this->activities(), 'status', 'key')["anime.list_refresh.$name"];

                return $refresh($name);
            });
            $trackers[$name] = static fn(): AnimeTrackerInterface => $tracker;
        }
        $this->log = new ActivityLog(new ArrayAdapter(), new LockFactory(new InMemoryStore()), new Clock());
        $progress = new ListRefreshProgress(new ArrayAdapter(), new ActivityPublisher($this->log, $this->createStub(HubInterface::class), new Clock(), new NullLogger()));

        return new CommandTester(new AnimeCacheRefreshCommand(new AnimeTrackerLocator(new ServiceLocator($trackers)), $settings, $progress, $registry ?? $this->createStub(ManagerRegistry::class), new NullLogger()));
    }

    /**
     * @return list<array<string, mixed>> what the panel shows
     */
    private function activities(): array
    {
        return $this->log->find(ActivitySite::Anime);
    }

    /**
     * @param class-string<AnimeTrackerInterface> $class
     */
    private function tracker(string $class, AnimeSettings $settings, ?MockResponse $answer = null): AnimeTrackerInterface
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($answer): MockResponse {
            $this->requests[] = $url . ' ' . ($options['body'] ?? '');

            return $answer ?? new JsonMockResponse(['data' => []]);
        }, 'https://tracker.example');
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturn([]);
        $denormalizer = $this->createStub(DenormalizerInterface::class);
        $denormalizer->method('denormalize')->willReturn([]);

        return new $class(new NullLogger(), $entityManager, $this->createStub(ListAnimeRepository::class),
            $client, $denormalizer, $this->createStub(ObjectMapperInterface::class), $settings);
    }
}
