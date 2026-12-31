<?php

namespace App\Tests\ElementagamesBundle\Service;

use App\ElementagamesBundle\Service\SilverPalaceService;
use App\GamesBundle\Model\Game\GachaBannerConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Banner groups of the Silver Palace pull tracker: known pools (the tabs of the game's records listed even without
 * pulls), pools found in the stored pulls and the pity limits of each banner kind.
 */
class SilverPalaceBannerConfigTest extends TestCase
{
    private static function game(): SilverPalaceService
    {
        return new SilverPalaceService(new NullLogger());
    }

    public function testTheKnownBannersAreConfigured(): void
    {
        $banners = self::game()->getGachaConfig()->getBanners();

        self::assertSame(['1001', '1002', '2001', '3001'], array_map('strval', array_keys($banners)), 'The tabs of the game\'s records');
        self::assertSame(
            [['Standard Repertoire', 80, 66, 10], ['Standard Monologue', 80, 66, 10], ['Limited-Time Repertoire', 100, 66, 10], ['Limited-Time Monologue', 80, 66, 10]],
            array_values(array_map(static fn (GachaBannerConfig $banner): array => [$banner->getName(), $banner->getSMaxPity(), $banner->getSSoftPity(), $banner->getAMaxPity()], $banners)),
        );
    }

    public function testStoredPoolsAddTheirGroupsInPoolIdOrder(): void
    {
        $groups = self::game()->getBannerGroups([
            'unknown' => null,
            5001 => 'Crimson Waltz',
            '4001' => 'Debut Performance',
            // A known pool keeps the game's name, whatever the language of its records
            '2001' => '限定公演',
            1001 => 'Something else',
        ]);

        self::assertSame(['1001', '1002', '2001', '3001', '4001', '5001', 'unknown'], array_column($groups, 'key'));
        self::assertSame(
            ['Standard Repertoire', 'Standard Monologue', 'Limited-Time Repertoire', 'Limited-Time Monologue', 'Debut Performance', 'Crimson Waltz', 'Unknown banner'],
            array_column($groups, 'name'),
        );
        self::assertSame([80, 80, 100, 80, 50, 80, 80], array_column($groups, 's_max_pity'));
        // The published soft pity of the four record banners. Debut Performance has none, the one of an unknown banner is not known
        self::assertSame([66, 66, 66, 66, null, null, null], array_column($groups, 's_soft_pity'));
        self::assertSame([false, false, true, true, false, false, false], array_column($groups, 'rate_up'));
        self::assertSame(['2001'], $groups['2001']['categories']);
        self::assertSame('limited_repertoire', $groups['2001']['kind']);
        self::assertNull($groups['unknown']['kind']);
    }

    /**
     * @return iterable<string, array{string, ?string, ?string, int, bool}>
     */
    public static function kinds(): iterable
    {
        yield 'known standard' => ['1001', null, SilverPalaceService::KIND_STANDARD_REPERTOIRE, 80, false];
        yield 'known debut' => ['4001', 'Anything', SilverPalaceService::KIND_DEBUT, 50, false];
        yield 'debut keyword' => ['4002', 'Debut Encore', SilverPalaceService::KIND_DEBUT, 50, false];
        yield 'limited repertoire' => ['2001', 'Limited-Time Repertoire', SilverPalaceService::KIND_LIMITED_REPERTOIRE, 100, true];
        yield 'known pool in another language' => ['2001', '限定公演', SilverPalaceService::KIND_LIMITED_REPERTOIRE, 100, true];
        yield 'known standard monologue without name' => ['1002', null, SilverPalaceService::KIND_STANDARD_MONOLOGUE, 80, false];
        yield 'limited-time keyword' => ['2002', 'Limited-Time Repertoire', SilverPalaceService::KIND_LIMITED_REPERTOIRE, 100, true];
        yield 'limited alone' => ['2002', 'Limited: Crimson Waltz', SilverPalaceService::KIND_LIMITED_REPERTOIRE, 100, true];
        yield 'limited monologue' => ['3001', 'LIMITED MONOLOGUE', SilverPalaceService::KIND_LIMITED_MONOLOGUE, 80, true];
        yield 'standard monologue' => ['1002', 'Standard Monologue', SilverPalaceService::KIND_STANDARD_MONOLOGUE, 80, false];
        yield 'no keyword' => ['5001', 'Crimson Waltz', null, 80, false];
        yield 'no name' => ['5002', null, null, 80, false];
    }

    #[DataProvider('kinds')]
    public function testBannerKindsComeFromThePoolIdThenFromTheName(string $poolId, ?string $name, ?string $kind, int $sMaxPity, bool $rateUp): void
    {
        $group = self::game()->getBannerGroup($poolId, $name);

        self::assertSame($kind, $group['kind']);
        self::assertSame($sMaxPity, $group['s_max_pity']);
        self::assertSame($rateUp, $group['rate_up']);
        self::assertSame($poolId, $group['key']);
    }

    public function testAPoolWithoutNameIsNamedAfterItsId(): void
    {
        self::assertSame('Banner 5002', self::game()->getBannerGroup('5002')['name']);
        self::assertSame('Crimson Waltz', self::game()->getBannerGroup('5001', 'Crimson Waltz')['name']);
    }

    public function testLevelsMapToStarsAndRateUp(): void
    {
        self::assertSame([3, 4, 4, 5, 5, null, null], array_map(SilverPalaceService::rarityForLevel(...), [0, 1, 2, 3, 4, 5, -1]));
        self::assertSame([null, false, true, false, true, null], array_map(SilverPalaceService::isUpForLevel(...), [0, 1, 2, 3, 4, 5]));
    }

    public function testTheRarityConfigCountsRevelations(): void
    {
        $rarity = self::game()->getRarityConfig();

        self::assertSame([5, 4, 3], [$rarity->getS()->getRarity(), $rarity->getA()->getRarity(), $rarity->getB()->getRarity()]);
        self::assertSame('5★', $rarity->getS()->getShort());
        self::assertSame('Revelations', $rarity->getPullLabel());
        self::assertSame(['plural' => 'Revelations', 'singular' => 'Revelation'], self::game()->getBannerPullLabels('1001'));
    }
}
