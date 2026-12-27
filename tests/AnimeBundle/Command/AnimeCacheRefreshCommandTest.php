<?php

namespace App\Tests\AnimeBundle\Command;

use App\AnimeBundle\Command\AnimeCacheRefreshCommand;
use App\AnimeBundle\Exception\CacheRefreshException;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\ListMangaRepository;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\AnimeTrackerLocator;
use App\AnimeBundle\Service\Tracker\AniListTracker;
use App\AnimeBundle\Service\Tracker\AnimeTrackerInterface;
use App\AnimeBundle\Service\Tracker\MyAnimeListTracker;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * anime:cache-refresh: which trackers it refreshes, and whose lists they read.
 */
class AnimeCacheRefreshCommandTest extends TestCase
{
    /** @var list<string> trackers whose anime list was refreshed */
    private array $refreshed = [];

    /** @var list<string> "URL body" of the requests to the trackers */
    private array $requests = [];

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
        $settings = $this->createStub(AnimeSettings::class);
        $settings->method('mainTracker')->willReturn('anilist');
        $trackers = [];
        foreach (['myanimelist', 'anilist'] as $name) {
            $tracker = $this->createStub(AnimeTrackerInterface::class);
            $tracker->method('refreshAnimeCache')->willReturnCallback(function () use ($name): array {
                $this->refreshed[] = $name;

                return [];
            });
            $trackers[$name] = static fn(): AnimeTrackerInterface => $tracker;
        }

        $tester = new CommandTester(new AnimeCacheRefreshCommand(new AnimeTrackerLocator(new ServiceLocator($trackers)), $settings));
        $tester->execute(['type' => 'anime', ...$options]);

        $tester->assertCommandIsSuccessful();
        self::assertSame($expected, $this->refreshed);
    }

    public function testTheTrackersReadTheListsOfTheUserOfTheSettings(): void
    {
        $settings = $this->createStub(AnimeSettings::class);
        $settings->method('trackerUser')->willReturnCallback(static fn(string $tracker): string => "user of $tracker");

        $this->tracker(MyAnimeListTracker::class, $settings)->refreshAnimeCache();
        $this->tracker(AniListTracker::class, $settings)->refreshMangaCache();

        self::assertStringContainsString('/v2/users/user%20of%20myanimelist/animelist?', $this->requests[0]);
        self::assertStringContainsString('"variables":{"userName":"user of anilist","type":"MANGA"}', $this->requests[1]);
    }

    public function testWithoutAUserNameNoRequestIsMade(): void
    {
        foreach ([MyAnimeListTracker::class, AniListTracker::class] as $class) {
            try {
                $this->tracker($class, $this->createStub(AnimeSettings::class))->refreshAnimeCache();
                self::fail('There is no list to read.');
            } catch (CacheRefreshException $e) {
                self::assertStringContainsString('user name: set it in the Settings page', $e->getPrevious()->getMessage());
            }
        }
        self::assertSame([], $this->requests);
    }

    /**
     * @param class-string<AnimeTrackerInterface> $class
     */
    private function tracker(string $class, AnimeSettings $settings): AnimeTrackerInterface
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->requests[] = $url . ' ' . ($options['body'] ?? '');

            return new JsonMockResponse(['data' => []]);
        }, 'https://tracker.example');
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturn([]);
        $denormalizer = $this->createStub(DenormalizerInterface::class);
        $denormalizer->method('denormalize')->willReturn([]);

        return new $class(new NullLogger(), $entityManager, $this->createStub(ListAnimeRepository::class),
            $this->createStub(ListMangaRepository::class), $client, $denormalizer, $this->createStub(ObjectMapperInterface::class), $settings);
    }
}
