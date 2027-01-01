<?php

namespace App\Tests\GamesBundle\Service;

use App\GamesBundle\Message\WarmUpPullImagesMessage;
use App\GamesBundle\Model\Game\PullItemIconQuery;
use App\GamesBundle\Model\Game\PullItemIconResolverInterface;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\GamesBundle\Service\Pull\Card\PullCardBuilderRegistry;
use App\GamesBundle\Service\PullImageWarmup;
use App\GamesBundle\Service\PullItemIconPathCodec;
use App\GamesBundle\Service\PullItemIconResolverManager;
use App\GamesBundle\Service\PullItemIconUrlBuilder;
use App\GryphlineBundle\Service\ArknightsEndfieldService;
use App\HoyoverseBundle\Service\HonkaiStarRailService;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Service\FilterService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The images of the catalog of a game. PullIconsWarmupCommandTest has the ones of the stored pulls.
 */
class PullImageWarmupTest extends TestCase
{
    private const string MARCH = 'hkrpg_global/id/character/1001.webp';
    private const string DAN_HENG = 'hkrpg_global/id/character/1002.webp';
    private const string CONE = 'hkrpg_global/id/weapon/23001.webp';

    /** @var list<string> "filter path" of each image that is there */
    private array $stored = [];

    /** @var list<string> */
    private array $made = [];

    /** @var list<object> */
    private array $queued = [];

    private int $secondsForAnImage = 1;

    public function testMakesTheImagesOfTheCatalogThatAreNotThere(): void
    {
        $this->stored = ['games_pull_item_icon '.self::DAN_HENG];

        $this->warmup()->run(new WarmUpPullImagesMessage(HonkaiStarRailService::GAME_BIZ));

        $this->assertSame([
            'games_pull_item_icon '.self::MARCH, 'games_pull_item_preview '.self::MARCH,
            'games_pull_item_preview '.self::DAN_HENG,
            'games_pull_item_icon '.self::CONE, 'games_pull_item_preview '.self::CONE,
        ], $this->made, 'Only the ones of this game');
        $this->assertSame([], $this->queued);
    }

    public function testAnImageThatCannotBeMadeDoesNotStopTheOthers(): void
    {
        $warmup = $this->warmup(broken: self::MARCH);

        $warmup->run(new WarmUpPullImagesMessage(HonkaiStarRailService::GAME_BIZ));

        $this->assertCount(4, $this->made);
        $this->assertSame([], $this->queued, 'The next update of the catalog tries again');
    }

    public function testALongRunGoesOnInAnotherOne(): void
    {
        $this->secondsForAnImage = 30;
        $warmup = $this->warmup();

        $warmup->run(new WarmUpPullImagesMessage(HonkaiStarRailService::GAME_BIZ));

        $this->assertEquals([new WarmUpPullImagesMessage(HonkaiStarRailService::GAME_BIZ, self::MARCH)], $this->queued);
        $this->assertCount(2, $this->made);

        $warmup->run($this->queued[0]);
        $this->assertEquals(new WarmUpPullImagesMessage(HonkaiStarRailService::GAME_BIZ, self::DAN_HENG), $this->queued[1]);
        $warmup->run($this->queued[1]);
        $warmup->run($this->queued[2]);

        $this->assertCount(6, array_unique($this->made));
        $this->assertCount(6, $this->made);
        $this->assertCount(3, $this->queued, 'The last one finds nothing left');
    }

    public function testAnUpdateOfACatalogQueuesIt(): void
    {
        $this->warmup()->start(HonkaiStarRailService::GAME_BIZ);

        $this->assertEquals([new WarmUpPullImagesMessage(HonkaiStarRailService::GAME_BIZ)], $this->queued);
        $this->assertSame([], $this->made);
    }

    private function warmup(?string $broken = null): PullImageWarmup
    {
        $clock = new MockClock('2027-01-01 06:00');
        $filterService = $this->createStub(FilterService::class);
        $filterService->method('warmUpCache')->willReturnCallback(function (string $path, string $filter) use ($clock, $broken): bool {
            $clock->sleep($this->secondsForAnImage);
            if ($path === $broken) {
                throw new NotLoadableException('No image could be downloaded.');
            }
            if (in_array("$filter $path", $this->stored, true)) {
                return false;
            }
            $this->stored[] = $this->made[] = "$filter $path";

            return true;
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->queued[] = $message;

            return new Envelope($message);
        });
        $resolvers = new PullItemIconResolverManager([self::resolver()]);

        return new PullImageWarmup(
            $this->createStub(GameProfileRegistry::class),
            $this->createStub(PullCardBuilderRegistry::class),
            $resolvers,
            new PullItemIconUrlBuilder($this->createStub(CacheManager::class), new PullItemIconPathCodec(), $resolvers),
            $filterService,
            $this->createStub(EntityManagerInterface::class),
            $bus,
            $clock,
            new NullLogger(),
        );
    }

    private static function resolver(): PullItemIconResolverInterface
    {
        return new class implements PullItemIconResolverInterface {
            public static function getSupportedGameServices(): array
            {
                return [HonkaiStarRailService::class => 100, ArknightsEndfieldService::class => 100];
            }

            public function getCatalogItems(string $gameService): iterable
            {
                if ($gameService === ArknightsEndfieldService::class) {
                    return [new PullItemIconQuery(itemId: 'chr_0004_pelica', itemType: 'char')];
                }

                return [
                    new PullItemIconQuery(itemId: '23001', itemType: 'Light Cone'),
                    new PullItemIconQuery(itemId: '1002', itemType: 'Character'),
                    new PullItemIconQuery(itemId: '1001', itemType: 'Character'),
                ];
            }

            public function resolveUrl(string|object $gameService, PullItemIconQuery $query): ?string
            {
                return null;
            }
        };
    }
}
