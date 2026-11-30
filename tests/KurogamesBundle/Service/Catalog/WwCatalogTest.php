<?php

namespace App\Tests\KurogamesBundle\Service\Catalog;

use App\KurogamesBundle\Model\Catalog\WwBannerPhase;
use App\KurogamesBundle\Service\Catalog\WwCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Phases of the fixture (resonators), as instants on the Europe server (UTC+1):
 *   3.5.0 "Starpath Reverbs": 2026-07-10 02:00:00Z - 2026-08-19 10:59:59Z, Jinhsi (1304)
 *   3.5.1:                    2026-07-10 02:00:00Z - 2026-07-30 08:59:59Z, Yangyang: Xuanling (1610), Aalto (1403)
 *   3.5.2:                    2026-07-30 09:00:00Z - 2026-08-19 10:59:59Z, Lynae (1509), Taoqi (1601)
 * The 3.5.1/3.5.2 change is at 02:00Z on the Asia servers and at 15:00Z on the America one.
 */
class WwCatalogTest extends TestCase
{
    private const int JINHSI = 1304;
    private const int XUANLING = 1610;
    private const int LYNAE = 1509;
    private const int VERINA = 1503;
    private const int AALTO = 1403;
    private const int TAOQI = 1601;
    private const int JADEHAVEN = 21050116;
    private const int VARIATION = 21020044;

    private WwCatalog $catalog;

    protected function setUp(): void
    {
        $this->catalog = WwCatalogFixture::builtCatalog(new ArrayAdapter());
    }

    public function testGetItem(): void
    {
        $xuanling = $this->catalog->getItem(self::XUANLING);
        $this->assertNotNull($xuanling);
        $this->assertSame(self::XUANLING, $xuanling->id);
        $this->assertSame('Yangyang: Xuanling', $xuanling->name);
        $this->assertSame(5, $xuanling->rarity);
        $this->assertSame('resonator', $xuanling->type);
        $this->assertSame('UIResources/Common/Image/IconRoleHeadCircle256/T_IconRoleHeadCircle256_70_UI', $xuanling->iconPath);
        $this->assertSame('UIResources/Common/Image/PixActivity/T_ActivityRoleXuanling', $xuanling->previewPath);

        $variation = $this->catalog->getItem(self::VARIATION);
        $this->assertNotNull($variation);
        $this->assertSame('weapon', $variation->type);
        $this->assertSame(4, $variation->rarity);
        $this->assertSame($variation->iconPath, $variation->previewPath);

        $this->assertNull($this->catalog->getItem(9999));
        $this->assertCount(12, $this->catalog->getItems());
        $this->assertTrue($this->catalog->isLoaded());
    }

    public function testPhasesAreUtcInstantsOldestFirst(): void
    {
        $phases = $this->catalog->getPhases(WwCatalog::POOL_FEATURED_RESONATOR);

        $this->assertContainsOnlyInstancesOf(WwBannerPhase::class, $phases);
        $this->assertSame(
            [
                // Same start: the lowest phase id first
                ['3.5.0', '2026-07-10 02:00:00 UTC', '2026-08-19 10:59:59 UTC', [self::JINHSI], 'Starpath Reverbs'],
                ['3.5.1', '2026-07-10 02:00:00 UTC', '2026-07-30 08:59:59 UTC', [self::XUANLING, self::AALTO], null],
                ['3.5.2', '2026-07-30 09:00:00 UTC', '2026-08-19 10:59:59 UTC', [self::LYNAE, self::TAOQI], null],
            ],
            array_map(static fn (WwBannerPhase $phase): array => [$phase->version, $phase->startAt->format('Y-m-d H:i:s e'), $phase->endAt->format('Y-m-d H:i:s e'), $phase->featured, $phase->title], $phases),
        );

        $weaponPhases = $this->catalog->getPhases(WwCatalog::POOL_FEATURED_WEAPON);
        $this->assertSame(['3.5.1', '3.5.2'], array_column($weaponPhases, 'version'));
        $this->assertSame([self::JADEHAVEN, self::VARIATION], $weaponPhases[0]->featured);

        foreach ([0, 3, 4, 13] as $cardPoolType) {
            $this->assertSame([], $this->catalog->getPhases($cardPoolType));
        }
    }

    public function testServerLocalLimitsFollowTheServer(): void
    {
        $asia = $this->catalog->getPhasesIn(WwCatalog::POOL_FEATURED_RESONATOR, new \DateTimeZone('Etc/GMT-8'));
        $america = $this->catalog->getPhasesIn(WwCatalog::POOL_FEATURED_RESONATOR, new \DateTimeZone('Etc/GMT+5'));

        // The zoned start is the same instant everywhere
        $this->assertSame('2026-07-10 02:00:00', $asia[1]->startAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-07-10 02:00:00', $america[1]->startAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-07-30 01:59:59', $asia[1]->endAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-07-30 14:59:59', $america[1]->endAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-07-30 02:00:00', $asia[2]->startAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-07-30 15:00:00', $america[2]->startAt->format('Y-m-d H:i:s'));
    }

    /**
     * @return iterable<string, array{int, int, int, string, ?bool}>
     */
    public static function europeRateUpProvider(): iterable
    {
        $resonators = WwCatalog::POOL_FEATURED_RESONATOR;
        $weapons = WwCatalog::POOL_FEATURED_WEAPON;

        yield '5★ featured by one of two overlapping phases' => [$resonators, self::XUANLING, 5, '2026-07-20 12:00:00', true];
        yield '5★ featured by the version-long phase' => [$resonators, self::JINHSI, 5, '2026-07-20 12:00:00', true];
        yield '5★ featured by the version-long phase in the second half' => [$resonators, self::JINHSI, 5, '2026-08-05 12:00:00', true];
        yield 'standard 5★: lost 50/50' => [$resonators, self::VERINA, 5, '2026-07-13 18:30:00', false];
        yield '5★ of the next phase, ten days before it' => [$resonators, self::LYNAE, 5, '2026-07-20 12:00:00', false];
        yield 'first second of a phase' => [$resonators, self::LYNAE, 5, '2026-07-30 09:00:00', true];
        yield 'last second of a phase' => [$resonators, self::XUANLING, 5, '2026-07-30 08:59:59', true];
        yield '5★ of the next phase, one hour before it: unknown' => [$resonators, self::LYNAE, 5, '2026-07-30 08:00:00', null];
        yield '5★ of the previous phase, half an hour after it: unknown' => [$resonators, self::XUANLING, 5, '2026-07-30 09:30:00', null];
        yield '5★ of the previous phase, twelve hours after it: unknown' => [$resonators, self::XUANLING, 5, '2026-07-30 20:59:59', null];
        yield '5★ of the previous phase, later' => [$resonators, self::XUANLING, 5, '2026-07-30 21:00:00', false];
        yield 'standard 5★ at a phase change: still a lost 50/50' => [$resonators, self::VERINA, 5, '2026-07-30 09:30:00', false];
        yield 'standard 5★ right after the version start' => [$resonators, self::VERINA, 5, '2026-07-10 02:05:00', false];
        yield 'featured 4★' => [$resonators, self::TAOQI, 4, '2026-08-01 20:00:00', true];
        yield '4★ featured by the other half' => [$resonators, self::AALTO, 4, '2026-08-01 20:00:00', false];
        yield '4★ of the next phase, one hour before it: unknown' => [$resonators, self::TAOQI, 4, '2026-07-30 08:00:00', null];
        yield '4★ weapon on the resonator banner' => [$resonators, self::VARIATION, 4, '2026-07-20 12:00:00', false];
        yield 'featured 5★ weapon' => [$weapons, self::JADEHAVEN, 5, '2026-07-20 12:00:00', true];
        yield 'featured 4★ weapon' => [$weapons, self::VARIATION, 4, '2026-08-05 12:00:00', true];
        yield '5★ weapon of the previous phase, later' => [$weapons, self::JADEHAVEN, 5, '2026-08-05 12:00:00', false];
        yield '4★ resonator on the weapon banner' => [$weapons, self::TAOQI, 4, '2026-08-05 12:00:00', false];
        yield 'resonator featured on the other banner only' => [$weapons, self::XUANLING, 5, '2026-07-20 12:00:00', false];
        yield 'before the first phase' => [$resonators, self::XUANLING, 5, '2026-07-10 01:59:59', null];
        yield 'after the last phase' => [$resonators, self::LYNAE, 5, '2026-08-19 11:00:00', null];
        yield 'unknown item' => [$resonators, 9999, 5, '2026-07-20 12:00:00', null];
        yield '3★' => [$resonators, self::VARIATION, 3, '2026-07-20 12:00:00', null];
        yield 'standard banner' => [3, self::VERINA, 5, '2026-07-20 12:00:00', null];
        yield 'beginner banner' => [5, self::VERINA, 5, '2026-07-20 12:00:00', null];
    }

    #[DataProvider('europeRateUpProvider')]
    public function testIsRateUpOnTheEuropeServer(int $cardPoolType, int $resourceId, int $rarity, string $pulledAtUtc, ?bool $expected): void
    {
        $pulledAt = new \DateTimeImmutable($pulledAtUtc, new \DateTimeZone('UTC'));

        $this->assertSame($expected, $this->catalog->isRateUpIn($cardPoolType, $resourceId, $rarity, $pulledAt, new \DateTimeZone('Etc/GMT-1')));
        // The instant counts, not the timezone it is expressed in
        $this->assertSame($expected, $this->catalog->isRateUpIn($cardPoolType, $resourceId, $rarity, $pulledAt->setTimezone(new \DateTimeZone('Asia/Tokyo')), new \DateTimeZone('+01:00')));
    }

    public function testIsRateUpFollowsTheServerOfTheProfile(): void
    {
        // 05:00Z on the change day: the second half runs in Asia, the first one in Europe and America
        $pulledAt = new \DateTimeImmutable('2026-07-30 05:00:00', new \DateTimeZone('UTC'));

        $this->assertTrue($this->catalog->isRateUpIn(1, self::LYNAE, 5, $pulledAt, new \DateTimeZone('Etc/GMT-8')));
        $this->assertNull($this->catalog->isRateUpIn(1, self::LYNAE, 5, $pulledAt, new \DateTimeZone('Etc/GMT-1')));
        $this->assertNull($this->catalog->isRateUpIn(1, self::LYNAE, 5, $pulledAt, new \DateTimeZone('Etc/GMT+5')));
        $this->assertTrue($this->catalog->isRateUpIn(1, self::XUANLING, 5, $pulledAt, new \DateTimeZone('Etc/GMT+5')));
        $this->assertNull($this->catalog->isRateUpIn(1, self::XUANLING, 5, $pulledAt, new \DateTimeZone('Etc/GMT-8')));
    }

    /**
     * @return iterable<string, array{int, int, int, string, ?bool}>
     */
    public static function unknownServerRateUpProvider(): iterable
    {
        yield 'every server agrees: featured' => [1, self::XUANLING, 5, '2026-07-20 12:00:00', true];
        yield 'every server agrees: lost 50/50' => [1, self::VERINA, 5, '2026-07-13 18:30:00', false];
        yield 'every server agrees at a phase change: lost 50/50' => [1, self::VERINA, 5, '2026-07-30 09:30:00', false];
        yield 'featured in Europe and Asia, not yet in America: unknown' => [1, self::LYNAE, 5, '2026-07-30 09:30:00', null];
        yield 'featured in Europe and America, no longer in Asia: unknown' => [1, self::XUANLING, 5, '2026-07-30 05:00:00', null];
        yield 'second half started everywhere' => [1, self::LYNAE, 5, '2026-07-30 15:00:00', true];
        yield 'first half over everywhere for more than twelve hours' => [1, self::XUANLING, 5, '2026-07-31 03:00:00', false];
        yield 'featured 4★' => [1, self::TAOQI, 4, '2026-08-01 20:00:00', true];
        yield '4★ weapon on the resonator banner' => [1, self::VARIATION, 4, '2026-07-13 18:30:00', false];
        yield 'featured weapon' => [2, self::JADEHAVEN, 5, '2026-07-20 12:00:00', true];
        yield 'no phase on one server' => [1, self::LYNAE, 5, '2026-08-19 08:00:00', null];
        yield 'unknown item' => [1, 9999, 5, '2026-07-20 12:00:00', null];
        yield 'standard banner' => [3, self::VERINA, 5, '2026-07-20 12:00:00', null];
    }

    #[DataProvider('unknownServerRateUpProvider')]
    public function testIsRateUpWithoutServerNeedsEveryServerToAgree(int $cardPoolType, int $resourceId, int $rarity, string $pulledAtUtc, ?bool $expected): void
    {
        $this->assertSame($expected, $this->catalog->isRateUp($cardPoolType, $resourceId, $rarity, new \DateTimeImmutable($pulledAtUtc, new \DateTimeZone('UTC'))));
    }

    public function testServersDisagreeingOnTheFlagGiveNoAnswer(): void
    {
        $pool = new ArrayAdapter();
        WwCatalogFixture::builtCatalog($pool);
        // Only UTC-5 and UTC+8 servers: at 14:30Z the first half still runs on one and ended 12.5 hours ago on the other
        $catalog = new WwCatalog($pool, ['Europe' => 'Etc/GMT-8']);
        $pulledAt = new \DateTimeImmutable('2026-07-30 14:30:00', new \DateTimeZone('UTC'));

        $this->assertTrue($catalog->isRateUpIn(1, self::XUANLING, 5, $pulledAt, new \DateTimeZone('Etc/GMT+5')));
        $this->assertFalse($catalog->isRateUpIn(1, self::XUANLING, 5, $pulledAt, new \DateTimeZone('Etc/GMT-8')));
        $this->assertNull($catalog->isRateUp(1, self::XUANLING, 5, $pulledAt));
    }

    public function testEmptyCatalogKnowsNothing(): void
    {
        $catalog = new WwCatalog(new ArrayAdapter());

        $this->assertFalse($catalog->isLoaded());
        $this->assertNull($catalog->getBuiltAt());
        $this->assertNull($catalog->getItem(self::XUANLING));
        $this->assertSame([], $catalog->getItems());
        $this->assertSame([], $catalog->getPhases(1));
        $this->assertNull($catalog->isRateUp(1, self::XUANLING, 5, new \DateTimeImmutable('2026-07-20 12:00:00')));
    }

    /**
     * The second half lists a rate-up name the catalog could not resolve: an item that is not in its list may be
     * that very rate-up, so the answer is unknown, never a lost 50/50.
     */
    public function testNonFeaturedItemOfAnIncompletePhaseIsUnknown(): void
    {
        $catalog = new WwCatalog(new ArrayAdapter());
        new WwCatalogFixture(WwCatalogFixture::filesWithAnUnresolvedRateUp())->updater($catalog)->update();
        $europe = new \DateTimeZone('Etc/GMT-1');
        $secondHalf = new \DateTimeImmutable('2026-08-05 12:00:00', new \DateTimeZone('UTC'));
        $firstHalf = new \DateTimeImmutable('2026-07-20 12:00:00', new \DateTimeZone('UTC'));

        $this->assertTrue($catalog->getPhasesIn(1, $europe)[2]->incomplete);
        $this->assertFalse($catalog->getPhasesIn(1, $europe)[1]->incomplete);

        // Not in the list of the incomplete phase: unknown, for both rarities
        $this->assertNull($catalog->isRateUpIn(1, self::VERINA, 5, $secondHalf, $europe));
        $this->assertNull($catalog->isRateUpIn(1, self::AALTO, 4, $secondHalf, $europe));
        $this->assertNull($catalog->isRateUp(1, self::VERINA, 5, $secondHalf));
        // What the list does hold stays certain
        $this->assertTrue($catalog->isRateUpIn(1, self::LYNAE, 5, $secondHalf, $europe));
        $this->assertTrue($catalog->isRateUpIn(1, self::TAOQI, 4, $secondHalf, $europe));
        $this->assertTrue($catalog->isRateUpIn(1, self::JINHSI, 5, $secondHalf, $europe));
        // A weapon is never featured on the resonator banner, whatever the list misses
        $this->assertFalse($catalog->isRateUpIn(1, self::VARIATION, 4, $secondHalf, $europe));
        // The complete phases answer as before
        $this->assertFalse($catalog->isRateUpIn(1, self::VERINA, 5, $firstHalf, $europe));
        $this->assertFalse($catalog->isRateUpIn(2, self::JADEHAVEN, 5, $secondHalf, $europe));
    }

    /**
     * A catalog stored before the flag existed has complete phases, until its next rebuild.
     */
    public function testStoredPhaseWithoutTheFlagIsComplete(): void
    {
        $pool = new ArrayAdapter();
        $pool->save($pool->getItem(WwCatalog::CACHE_KEY)->set([
            'items' => [
                1403 => ['name' => 'Aalto', 'rarity' => 4, 'type' => 'resonator'],
                1503 => ['name' => 'Verina', 'rarity' => 5, 'type' => 'resonator'],
            ],
            'phases' => ['resonator' => [
                ['id' => 1, 'version' => '1.0.1', 'start' => ['at' => '2026-01-01 10:00:00', 'offset' => 8], 'end' => ['at' => '2026-01-20 09:59:59', 'offset' => null], 'up' => [1403]],
            ]],
        ]));
        $catalog = new WwCatalog($pool);

        $this->assertFalse($catalog->getPhases(1)[0]->incomplete);
        $this->assertFalse($catalog->isRateUpIn(1, 1503, 5, new \DateTimeImmutable('2026-01-10 12:00:00', new \DateTimeZone('UTC')), new \DateTimeZone('Etc/GMT-1')));
    }

    public function testMalformedStoredEntriesAreIgnored(): void
    {
        $pool = new ArrayAdapter();
        $item = $pool->getItem(WwCatalog::CACHE_KEY);
        $item->set([
            'built_at' => '2026-11-28T19:00:00+00:00',
            'items' => [
                1403 => ['name' => 'Aalto', 'rarity' => 4, 'type' => 'resonator', 'icon' => '', 'preview' => 7],
                1404 => ['name' => 'No rarity', 'type' => 'resonator'],
                1405 => ['name' => 'Odd type', 'rarity' => 5, 'type' => 'echo'],
                'x' => ['name' => 'Odd id', 'rarity' => 5, 'type' => 'weapon'],
            ],
            'phases' => [
                'resonator' => [
                    ['id' => 1, 'version' => '1.0.1', 'start' => ['at' => '2026-01-01 10:00:00', 'offset' => 8], 'end' => ['at' => '2026-01-20 09:59:59'], 'up' => [1403, '1404', 1403]],
                    ['id' => 2, 'version' => '1.0.2', 'start' => ['at' => 'soon', 'offset' => null], 'end' => ['at' => '2026-02-20 09:59:59', 'offset' => null], 'up' => []],
                    'garbage',
                ],
                'echo' => [['id' => 3]],
            ],
        ]);
        $pool->save($item);

        $catalog = new WwCatalog($pool);

        $this->assertSame([1403], array_column($catalog->getItems(), 'id'));
        $this->assertNull($catalog->getItem(1403)->iconPath);
        $this->assertNull($catalog->getItem(1403)->previewPath);
        $phases = $catalog->getPhases(1);
        $this->assertCount(1, $phases);
        $this->assertSame([1403], $phases[0]->featured);
        $this->assertSame([], $catalog->getPhases(2));
    }

    public function testCatalogIsMemoisedUntilReset(): void
    {
        $pool = new ArrayAdapter();
        $reader = new WwCatalog($pool);
        $this->assertNull($reader->getItem(self::XUANLING));

        WwCatalogFixture::builtCatalog($pool);

        $this->assertNull($reader->getItem(self::XUANLING));
        $reader->reset();
        $this->assertNotNull($reader->getItem(self::XUANLING));
        $this->assertTrue($reader->isRateUp(1, self::XUANLING, 5, new \DateTimeImmutable('2026-07-20 12:00:00', new \DateTimeZone('UTC'))));
    }
}
