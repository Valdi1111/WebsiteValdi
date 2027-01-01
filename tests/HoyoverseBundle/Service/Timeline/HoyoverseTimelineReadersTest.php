<?php

namespace App\Tests\HoyoverseBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\TimelineItem;
use App\HoyoverseBundle\Service\Catalog\GiCatalog;
use App\HoyoverseBundle\Service\Timeline\GiBannerReader;
use App\HoyoverseBundle\Service\Timeline\HsrCalendarReader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

class HoyoverseTimelineReadersTest extends TestCase
{
    private const string EUROPE = '+01:00';

    /**
     * @param list<TimelineItem> $items
     *
     * @return list<array{string, string, string, string}>
     */
    private static function summary(array $items): array
    {
        $europe = new \DateTimeZone(self::EUROPE);

        return array_map(static fn (TimelineItem $item): array => [
            $item->key,
            $item->name,
            $item->start->toInstant($europe)->setTimezone($europe)->format('Y-m-d H:i'),
            $item->end->toInstant($europe)->setTimezone($europe)->format('Y-m-d H:i'),
        ], $items);
    }

    public function testCalendarOfStarRail(): void
    {
        $client = new MockHttpClient(function (string $method, string $url): JsonMockResponse {
            $this->assertSame('https://api.ennead.cc/mihoyo/starrail/calendar', $url);

            // Reduced from the answer of 2027-01-01
            return new JsonMockResponse([
                'events' => [
                    ['id' => 305, 'name' => 'Gift of Odyssey', 'description' => '', 'rewards' => [['name' => 'Star Rail Special Pass', 'amount' => 10], ['name' => 'Eous', 'amount' => 0]], 'image_url' => 'https://static.wikia.nocookie.net/gift.png', 'start_time' => 1797908400, 'end_time' => 1801364399],
                    ['id' => 303, 'name' => 'Containment Starts With a Roll', 'description' => 'Numerous items have vanished.', 'rewards' => [], 'image_url' => null, 'start_time' => 1799838000, 'end_time' => 1801425599],
                    ['id' => 999, 'name' => 'Not dated yet', 'image_url' => null, 'start_time' => 0, 'end_time' => 0],
                ],
                'banners' => [
                    ['id' => 108, 'name' => '', 'characters' => [['id' => 1510, 'name' => 'Ellen', 'rarity' => 5], ['name' => 'Astra Yao', 'rarity' => 5], ['name' => 'Natasha', 'rarity' => 4]], 'light_cones' => [], 'start_time' => 1797991200, 'end_time' => 1801425540],
                    ['id' => 112, 'name' => '', 'characters' => [], 'light_cones' => [['name' => 'Summer Rides the Surf', 'rarity' => 5]], 'start_time' => 1799838000, 'end_time' => 1801425540],
                ],
                'challenges' => [['id' => 12, 'name' => 'Glee and Gloom', 'start_time' => 1797980400, 'end_time' => 1801432800]],
            ]);
        }, 'https://api.ennead.cc');

        $items = new HsrCalendarReader($client)->read();

        $this->assertSame([
            ['305', 'Gift of Odyssey', '2026-12-22 04:00', '2027-01-31 03:59'],
            ['303', 'Containment Starts With a Roll', '2027-01-13 12:00', '2027-01-31 20:59'],
            ['character:108', 'Ellen, Astra Yao', '2026-12-23 03:00', '2027-01-31 20:59'],
            ['weapon:112', 'Summer Rides the Surf', '2027-01-13 12:00', '2027-01-31 20:59'],
        ], self::summary($items));
        $this->assertSame('https://static.wikia.nocookie.net/gift.png', $items[0]->imageUrl);
        $this->assertSame(['Rewards: Star Rail Special Pass x10, Eous', 'Numerous items have vanished.', null, null], array_column($items, 'description'));
        $this->assertSame([null, null, 'character', 'weapon'], array_column($items, 'category'));
        $this->assertSame([['item_id' => '1510', 'name' => 'Ellen'], ['item_id' => null, 'name' => 'Astra Yao']], $items[2]->featured);
    }

    public function testACalendarThatCannotBeReadIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('api.ennead.cc');

        new HsrCalendarReader(new MockHttpClient(new MockResponse('', ['http_code' => 503]), 'https://api.ennead.cc'))->read();
    }

    public function testBannersOfTheStoredCatalogNameTheirFiveStars(): void
    {
        $catalog = new GiCatalog(new ArrayAdapter());
        $item = static fn (string $id, string $name, ?string $displayName, int $rarity, string $category): array => ['id' => $id, 'name' => $name, 'display_name' => $displayName, 'rarity' => $rarity, 'category' => $category];
        $phase = static fn (string $category, array $up, array $upA): array => [
            'id' => 1, 'category' => $category, 'version' => '7.3.1', 'title' => null, 'up' => $up, 'up_a' => $upA,
            'start' => ['at' => '2026-12-16 11:00:00', 'offset' => 8], 'end' => ['at' => '2027-01-05 17:59:59', 'offset' => null],
        ];
        $catalog->save([
            'fetched_at' => '2027-01-01T06:00:00+01:00',
            'items' => [
                '1' => $item('1', 'Anastasya', null, 5, 'character'),
                '2' => $item('2', 'Danica', 'Danica of the Palace', 5, 'character'),
                '3' => $item('3', 'Sucrose', null, 4, 'character'),
                '4' => $item('4', 'Silverdawn', null, 5, 'weapon'),
            ],
            'phases' => [$phase('character', ['1', '2'], ['3']), $phase('weapon', ['4'], [])],
        ]);

        $this->assertSame([
            ['character:7.3.1', 'Anastasya, Danica of the Palace', '2026-12-16 04:00', '2027-01-05 17:59'],
            ['weapon:7.3.1', 'Silverdawn', '2026-12-16 04:00', '2027-01-05 17:59'],
        ], self::summary($items = new GiBannerReader($catalog)->read()));
        // The ids of irminsul.gg are not the ones of the game: the icons are found by name
        $this->assertSame([['item_id' => null, 'name' => 'Anastasya'], ['item_id' => null, 'name' => 'Danica of the Palace']], $items[0]->featured);
    }

    public function testWithoutACatalogThereIsNoBanner(): void
    {
        $this->assertSame([], new GiBannerReader(new GiCatalog(new ArrayAdapter()))->read());
    }
}
