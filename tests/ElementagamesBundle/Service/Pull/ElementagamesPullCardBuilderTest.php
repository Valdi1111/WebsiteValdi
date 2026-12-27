<?php

namespace App\Tests\ElementagamesBundle\Service\Pull;

use App\CoreBundle\Doctrine\WallClockDateTimeImmutableType;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Repository\ElementagamesPullRepository;
use App\ElementagamesBundle\Service\Pull\ElementagamesPullCardBuilder;
use App\ElementagamesBundle\Service\Pull\SilverPalacePullStatsCalculator;
use App\ElementagamesBundle\Service\SilverPalaceService;
use App\GamesBundle\Model\Pull\PullOrigin;
use App\GamesBundle\Service\Pull\Card\PullCardSectionFactory;
use App\GamesBundle\Service\PullItemIconPathCodec;
use App\GamesBundle\Service\PullItemIconResolverManager;
use App\GamesBundle\Service\PullItemIconUrlBuilder;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * The pulls card of a Silver Palace profile: banners with pulls only, the pools found in the stored pulls, no icons.
 */
class ElementagamesPullCardBuilderTest extends TestCase
{
    private function builder(): ElementagamesPullCardBuilder
    {
        $game = new SilverPalaceService(new NullLogger());
        $row = static fn (int $id, string $poolId, string $pulledAt, int $level, string $name): array => [
            'id' => $id,
            'poolId' => $poolId,
            'bannerName' => $poolId === '2001' ? 'Limited Repertoire' : 'Standard Repertoire',
            'pulledAt' => WallClockDateTimeImmutableType::fromString($pulledAt),
            'groupPosition' => 0,
            'itemName' => $name,
            'itemType' => 'Character',
            'level' => $level,
            'rarity' => SilverPalaceService::rarityForLevel($level),
            'isUp' => SilverPalaceService::isUpForLevel($level),
            'origin' => PullOrigin::Recorded,
        ];
        $rows = [
            '1001' => [$row(1, '1001', '2026-11-01 10:00:00', 0, 'Blue'), $row(2, '1001', '2026-11-01 10:01:00', 3, 'Sylvie')],
            '2001' => [$row(3, '2001', '2026-12-01 10:00:00', 3, 'Lost'), $row(4, '2001', '2026-12-01 10:01:00', 4, 'Featured')],
        ];
        $repository = $this->createStub(ElementagamesPullRepository::class);
        $repository->method('findPoolNames')->willReturn([1001 => 'Standard Repertoire', 2001 => 'Limited Repertoire']);
        $repository->method('findBannerRows')->willReturnCallback(static fn (ElementagamesGameProfile $profile, string $poolId): array => $rows[$poolId] ?? []);

        // No icon resolver knows Silver Palace: every item path is null
        $iconUrlBuilder = new PullItemIconUrlBuilder($this->createStub(CacheManager::class), new PullItemIconPathCodec(), new PullItemIconResolverManager([]));

        return new ElementagamesPullCardBuilder(
            new ServiceLocator([(string) SilverPalaceService::GAME_ID => static fn (): SilverPalaceService => $game]),
            $repository,
            new SilverPalacePullStatsCalculator(),
            new PullCardSectionFactory($iconUrlBuilder),
            new MockClock('2026-12-18 10:00:00'),
        );
    }

    private static function profile(): ElementagamesGameProfile
    {
        return (new ElementagamesGameProfile())->setGameId(SilverPalaceService::GAME_ID)->setGameUid('978000123456')->setNickname('Silverette');
    }

    public function testTheProfileCardHasTheBannersWithPulls(): void
    {
        $card = $this->builder()->build(self::profile(), showPlayer: true);

        self::assertSame('Silver Palace', $card->gameName);
        self::assertSame('All banners', $card->title);
        self::assertSame('5-Star', $card->sLabel);
        self::assertSame('Revelations', $card->pullLabel);
        self::assertSame(['Standard Repertoire', 'Limited-Time Repertoire'], array_map(static fn ($section): string => $section->name, $card->sections), 'The Monologues have no pulls');
        self::assertSame('Silverette', $card->playerName);

        $limited = $card->sections[1];
        self::assertSame(100, $limited->sMaxPity);
        self::assertSame(['Featured', 'Lost'], array_map(static fn ($item): string => $item->name, $limited->items));
        self::assertSame(1, $limited->upCount);
        self::assertSame(2, $limited->upKnown);
        self::assertNull($limited->items[0]->iconPath);
        // A standard banner has no 50/50: its 5★ do not count in the UP ratio
        self::assertSame(0, $card->sections[0]->upKnown);
    }

    public function testACardOfOneBannerTakesAStoredPool(): void
    {
        $card = $this->builder()->build(self::profile(), '2001');

        self::assertSame('Limited-Time Repertoire', $card->title);
        self::assertCount(1, $card->sections);
        self::assertNull($card->playerName);
    }

    public function testAnUnknownBannerIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown banner "9999".');

        $this->builder()->build(self::profile(), '9999');
    }

    /**
     * The chat command lists the configured banners and every pool with stored pulls (limited banners, "unknown"),
     * the same set build() accepts.
     */
    public function testTheBannersOfTheProfileAndTheSupportedProfiles(): void
    {
        $builder = $this->builder();

        self::assertSame('elementagames', $builder::getProviderKey());
        self::assertSame([
            ['key' => '1001', 'name' => 'Standard Repertoire'],
            ['key' => '1002', 'name' => 'Standard Monologue'],
            ['key' => '2001', 'name' => 'Limited-Time Repertoire'],
            ['key' => '3001', 'name' => 'Limited-Time Monologue'],
        ], $builder->getBanners(self::profile()));
        self::assertTrue($builder->supports(self::profile()));
        self::assertFalse($builder->supports((new ElementagamesGameProfile())->setGameId(99)), 'Unknown game');
        self::assertFalse($builder->supports(new HoyoverseGameProfile()));
    }

    public function testTheExportReadsEveryRowInTheTimezoneOfAKnownServer(): void
    {
        $export = $this->builder()->buildExport(self::profile()->setRegion('EU'));
        $banners = iterator_to_array($export->banners);

        self::assertSame('Etc/GMT-1', $export->timezone?->getName());
        self::assertSame(['Lost', 'Featured'], array_column($banners['Limited-Time Repertoire'], 'name'));
        self::assertSame([false, true], array_column($banners['Limited-Time Repertoire'], 'is_up'));
        self::assertNull($this->builder()->buildExport(self::profile())->timezone);
        self::assertSame(['Limited-Time Repertoire'], array_keys(iterator_to_array($this->builder()->buildExport(self::profile(), '2001')->banners)));
        self::assertFalse($this->builder()->buildExport(self::profile(), '9999')->banners->valid());
    }
}
