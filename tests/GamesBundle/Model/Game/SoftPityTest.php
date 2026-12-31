<?php

namespace App\Tests\GamesBundle\Model\Game;

use App\GamesBundle\Model\Game\GachaBannerConfig;
use App\GamesBundle\Model\Game\GachaConfig;
use App\GryphlineBundle\Service\ArknightsEndfieldService;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\HonkaiStarRailService;
use App\HoyoverseBundle\Service\ZenlessZoneZeroService;
use App\KurogamesBundle\Service\Pull\WwConveneBanners;
use App\PerfectworldBundle\Service\NevernessToEvernessService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The first pull with a raised S chance, per banner of every game whose banners are a GachaConfig (Silver Palace has
 * its own test, SilverPalaceBannerConfigTest).
 */
class SoftPityTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(): GachaConfig, array<array-key, ?int>}>
     */
    public static function gameProvider(): iterable
    {
        yield 'Genshin Impact' => [static fn (): GachaConfig => new GenshinImpactService(new NullLogger())->getGachaConfig(), ['301' => 74, '302' => 63, '200' => 74, '100' => null, '500' => 74]];
        yield 'Honkai: Star Rail' => [static fn (): GachaConfig => new HonkaiStarRailService(new NullLogger())->getGachaConfig(), ['11' => 74, '12' => 66, '21' => 74, '22' => 66, '1' => 74, '2' => null]];
        yield 'Zenless Zone Zero' => [static fn (): GachaConfig => new ZenlessZoneZeroService(new NullLogger())->getGachaConfig(), ['2' => 74, '3' => 65, '12' => 74, '13' => 65, '1' => 74, '5' => 65]];
        yield 'Arknights: Endfield' => [static fn (): GachaConfig => new \ReflectionClass(ArknightsEndfieldService::class)->newInstanceWithoutConstructor()->getGachaConfig(), [
            ArknightsEndfieldService::POOL_CHARTERED => 66,
            ArknightsEndfieldService::POOL_RERUN => 66,
            ArknightsEndfieldService::POOL_JOINT => 66,
            ArknightsEndfieldService::POOL_STANDARD => 66,
            ArknightsEndfieldService::POOL_WEAPON => null,
            ArknightsEndfieldService::POOL_WEAPON_RERUN => null,
            ArknightsEndfieldService::POOL_BEGINNER => null,
        ]];
        yield 'Neverness to Everness' => [static fn (): GachaConfig => new NevernessToEvernessService(new NullLogger())->getGachaConfig(), [
            NevernessToEvernessService::BANNER_LIMITED => 71,
            NevernessToEvernessService::BANNER_STANDARD => 71,
            NevernessToEvernessService::BANNER_ARC => null,
        ]];
        yield 'Wuthering Waves' => [WwConveneBanners::getGachaConfig(...), [5 => null] + array_fill_keys(WwConveneBanners::types(), 66)];
    }

    /**
     * @param \Closure(): GachaConfig $config
     * @param array<array-key, ?int>  $expected soft pity by banner key
     */
    #[DataProvider('gameProvider')]
    public function testSoftPityOfEveryBanner(\Closure $config, array $expected): void
    {
        $actual = array_map(static fn (array $group): ?int => $group['s_soft_pity'], $config()->getBannerGroups());

        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    public function testABannerHasNoSoftPityUnlessToldSo(): void
    {
        $this->assertNull(new GachaBannerConfig('1', 'Banner')->toGroupArray()['s_soft_pity']);
    }
}
