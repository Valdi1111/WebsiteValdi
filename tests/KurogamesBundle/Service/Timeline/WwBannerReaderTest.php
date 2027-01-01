<?php

namespace App\Tests\KurogamesBundle\Service\Timeline;

use App\KurogamesBundle\Service\Catalog\WwCatalog;
use App\KurogamesBundle\Service\Timeline\WwBannerReader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class WwBannerReaderTest extends TestCase
{
    public function testBannersNameTheirFiveStars(): void
    {
        $item = static fn (string $name, int $rarity, string $type): array => ['name' => $name, 'rarity' => $rarity, 'type' => $type, 'icon' => null, 'preview' => null];
        $phase = static fn (array $up): array => [
            'id' => 1, 'version' => '4.0.3', 'title' => 'Collab Resonator Convene', 'up' => $up, 'incomplete' => false,
            'start' => ['at' => '2026-12-22 11:00:00', 'offset' => 8], 'end' => ['at' => '2027-02-01 11:59:59', 'offset' => null],
        ];
        $catalog = new WwCatalog(new ArrayAdapter());
        $catalog->save([
            'built_at' => '2027-01-01T06:00:00+01:00',
            'versions' => ['live' => '4.0', 'latest' => '4.0'],
            'items' => [
                1601 => $item('Lucy', 5, WwCatalog::TYPE_RESONATOR),
                1602 => $item('Rebecca', 5, WwCatalog::TYPE_RESONATOR),
                1603 => $item('Chixia', 4, WwCatalog::TYPE_RESONATOR),
                21010011 => $item('Skull Thrasher', 5, WwCatalog::TYPE_WEAPON),
            ],
            'phases' => [WwCatalog::TYPE_RESONATOR => [$phase([1601, 1602, 1603])], WwCatalog::TYPE_WEAPON => [$phase([21010011])]],
        ]);

        $items = new WwBannerReader($catalog)->read();

        $this->assertSame(['Lucy, Rebecca', 'Skull Thrasher'], array_column($items, 'name'));
        $this->assertSame(['character:4.0.3', 'weapon:4.0.3'], array_column($items, 'key'));
        $this->assertSame('Collab Resonator Convene', $items[0]->label);
    }
}
