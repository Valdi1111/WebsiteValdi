<?php

namespace App\Tests\KurogamesBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\TimelineItem;
use App\KurogamesBundle\Service\Catalog\WwCatalog;
use App\KurogamesBundle\Service\Timeline\WwBannerReader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class WwBannerReaderTest extends TestCase
{
    private static function catalog(): WwCatalog
    {
        $item = static fn (string $name, int $rarity, string $type): array => ['name' => $name, 'rarity' => $rarity, 'type' => $type, 'icon' => null, 'preview' => null];
        $phase = static fn (string $version, array $start, string $end, array $up, ?string $title = null): array => [
            'id' => 1, 'version' => $version, 'title' => $title, 'up' => $up, 'incomplete' => false,
            'start' => ['at' => $start[0], 'offset' => $start[1]], 'end' => ['at' => $end, 'offset' => null],
        ];
        $catalog = new WwCatalog(new ArrayAdapter());
        $catalog->save([
            'built_at' => '2027-01-01T06:00:00+01:00',
            'versions' => ['live' => '4.0', 'latest' => '4.0'],
            'items' => [
                1601 => $item('Lucy', 5, WwCatalog::TYPE_RESONATOR),
                1602 => $item('Rebecca', 5, WwCatalog::TYPE_RESONATOR),
                1603 => $item('Chixia', 4, WwCatalog::TYPE_RESONATOR),
                1604 => $item('Anna', 5, WwCatalog::TYPE_RESONATOR),
                1605 => $item('Aemeath', 5, WwCatalog::TYPE_RESONATOR),
                1606 => $item('Lucielle', 5, WwCatalog::TYPE_RESONATOR),
                21010011 => $item('Nightmare\'s Desire', 5, WwCatalog::TYPE_WEAPON),
            ],
            'phases' => [
                // As irminsul.gg had them on 2027-01-01: the first phase ends two days early
                WwCatalog::TYPE_RESONATOR => [
                    $phase('3.5.2', ['2026-07-30 10:00:00', null], '2026-08-19 11:59:59', [1605]),
                    $phase('4.0.1', ['2026-12-22 11:00:00', 8], '2027-01-12 09:59:59', [1604, 1605, 1603]),
                    $phase('4.0.2', ['2027-01-12 10:00:00', null], '2027-02-01 11:59:59', [1606, 1603]),
                    $phase('4.0.3', ['2026-12-22 11:00:00', 8], '2027-02-01 11:59:59', [1601, 1602], 'Collab Resonator Convene'),
                ],
                WwCatalog::TYPE_WEAPON => [$phase('4.0.1', ['2026-12-22 11:00:00', 8], '2027-01-12 09:59:59', [21010011])],
            ],
        ]);

        return $catalog;
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    private static function read(string $now, bool $withNotices = true): array
    {
        $europe = new \DateTimeZone('+01:00');

        return array_column(array_map(static fn (TimelineItem $item): array => [
            $item->key,
            [$item->name, $item->start->toInstant($europe)->setTimezone($europe)->format('Y-m-d H:i:s'), $item->end->toInstant($europe)->setTimezone($europe)->format('Y-m-d H:i:s')],
        ], new WwBannerReader(self::catalog(), WwNoticeFixture::client($withNotices), WwNoticeFixture::parser(), WwNoticeFixture::clock($now))->read()), 1, 0);
    }

    public function testTheRunningBannersHaveTheDatesOfTheirNotices(): void
    {
        $this->assertSame([
            'character:3.5.2' => ['Aemeath', '2026-07-30 10:00:00', '2026-08-19 11:59:59'],
            'character:4.0.1' => ['Anna, Aemeath', '2026-12-22 04:00:00', '2027-01-14 09:59:59'],
            'character:4.0.2' => ['Lucielle', '2027-01-14 10:00:00', '2027-02-01 11:59:59'],
            'character:4.0.3' => ['Lucy, Rebecca', '2026-12-22 04:00:00', '2027-02-01 11:59:59'],
            'weapon:4.0.1' => ['Nightmare\'s Desire', '2026-12-22 04:00:00', '2027-01-14 09:59:59'],
        ], self::read('2027-01-01 12:00:00 UTC'));
    }

    public function testTheItemsHaveTheirGameIds(): void
    {
        $banners = new WwBannerReader(self::catalog(), WwNoticeFixture::client(), WwNoticeFixture::parser(), WwNoticeFixture::clock())->read();

        $this->assertSame([['item_id' => '1604', 'name' => 'Anna'], ['item_id' => '1605', 'name' => 'Aemeath']], array_column($banners, 'featured', 'key')['character:4.0.1']);
    }

    /**
     * The notice closes with the banner, and the catalog still has the wrong end.
     */
    public function testABannerThatHasJustEndedKeepsTheDatesOfItsNotice(): void
    {
        $this->assertSame(['character:3.5.2', 'character:4.0.2', 'character:4.0.3'], array_keys(self::read('2027-01-15 05:30:00 UTC', false)));
        $this->assertCount(5, self::read('2027-02-20 05:30:00 UTC', false), 'Never empty, also when the catalog has no next banner yet');
    }
}
