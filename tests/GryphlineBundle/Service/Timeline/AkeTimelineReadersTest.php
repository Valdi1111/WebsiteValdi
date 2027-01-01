<?php

namespace App\Tests\GryphlineBundle\Service\Timeline;

use App\GamesBundle\Entity\TimelineDate;
use App\GamesBundle\Entity\TimelineEntry;
use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Repository\TimelineEntryRepository;
use App\GryphlineBundle\Service\Catalog\AkeCatalog;
use App\GryphlineBundle\Service\Catalog\AkeDataClient;
use App\GryphlineBundle\Service\Timeline\AkeBannerReader;
use App\GryphlineBundle\Service\Timeline\AkeEventReader;
use App\Tests\GryphlineBundle\Service\Catalog\AkeDataFixture;
use App\Tests\GryphlineBundle\Service\Catalog\EndfieldIrminsulFixture;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * Rows copied from version 1.7.2@13078852-8 of AkeData, and banners from irminsul.gg, on 2027-01-01.
 */
class AkeTimelineReadersTest extends TestCase
{
    private const string TIMES = AkeDataFixture::LATEST_PATH . '/TimeRangeTable.json';
    private const string ACTIVITIES = AkeDataFixture::LATEST_PATH . '/ActivityTable.json';
    private const string TEXTS = AkeDataFixture::LATEST_PATH . '/I18nTextTable_EN.json';

    /**
     * @param array{string, string} $asia    opening and closing
     * @param array{string, string} $america
     *
     * @return array<string, mixed>
     */
    private static function range(array $asia, array $america): array
    {
        $row = static fn (array $range): array => ['openTime' => $range[0], 'closeTime' => $range[1]];

        return ['timeRangeList' => [$row($asia), $row($asia), $row($america)]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function activity(int $type, string $timeId, int $textId, string $image = ''): array
    {
        return ['type' => $type, 'timeId' => $timeId, 'name' => ['id' => $textId, 'text' => ''], 'desc' => ['id' => -$textId, 'text' => ''], 'tabImg' => $image];
    }

    private static function fixture(): AkeDataFixture
    {
        return new AkeDataFixture([
            self::TIMES => [
                'time_cardgame' => self::range(['2026/12/16 12:00:00', '2027/1/7 6:00:00'], ['2026/12/16 12:00:00', '2027/1/6 17:00:00']),
                'time_over' => self::range(['2026/11/5 12:00:00', '2026/11/19 12:00:00'], ['2026/11/5 12:00:00', '2026/11/19 12:00:00']),
                'time_permanent' => self::range(['2026/12/16 12:00:00', ''], ['2026/12/16 12:00:00', '']),
                'time_contract' => self::range(['2026/12/5 12:00:00', '2027/1/12 4:00:00'], ['2026/12/5 12:00:00', '2027/1/12 4:00:00']),
                'time_contract_stage_2' => self::range(['2026/12/12 12:00:00', '2027/1/4 17:00:00'], ['2026/12/12 12:00:00', '2027/1/4 17:00:00']),
                'time_contract_stage_3' => self::range(['2027/1/4 17:00:00', '2027/1/12 4:00:00'], ['2027/1/4 17:00:00', '2027/1/12 4:00:00']),
                'time_rerun_1_7_3' => self::range(['2026/12/16 12:00:00', '2027/1/7 6:00:00'], ['2026/12/16 12:00:00', '2027/1/6 17:00:00']),
                'time_joint_1_2_2' => self::range(['2026/5/14 12:00:00', '2026/6/5 6:00:00'], ['2026/5/14 12:00:00', '2026/6/4 17:00:00']),
                'time_weaponbox_1_2_2' => self::range(['2026/5/22 12:00:00', '2026/6/5 6:00:00'], ['2026/5/22 12:00:00', '2026/6/4 17:00:00']),
                // Same version as a banner, but another opening
                'time_special_2_0_1' => self::range(['2026/1/1 12:00:00', '2026/1/2 12:00:00'], ['2026/1/1 12:00:00', '2026/1/2 12:00:00']),
            ],
            self::ACTIVITIES => [
                'activity_cardgame_v1d7' => self::activity(71, 'time_cardgame', 4242, 'activity_tab_bg_cardGame_1'),
                'activity_over' => self::activity(1, 'time_over', 1),
                'activity_permanent' => self::activity(1, 'time_permanent', 2),
                'activity_contract' => self::activity(30, 'time_contract', 3),
                'activity_trial' => self::activity(9, 'time_cardgame', 5),
            ],
            self::TEXTS => ['4242' => "Lucky Carrot's Games of Wonder", '-4242' => "Step right up!\n<b>Win</b> prizes.", '3' => '<b>Contingency Contract</b>', '5' => 'Combat Drills'],
        ]);
    }

    private function eventReader(AkeDataFixture $fixture, TimelineEntry ...$stored): AkeEventReader
    {
        $repository = $this->createStub(TimelineEntryRepository::class);
        $repository->method('findOfGame')->willReturn($stored);

        return new AkeEventReader(new AkeDataClient($fixture->client()), $repository, new MockClock('2027-01-01 12:00:00 UTC'));
    }

    /**
     * @param list<TimelineItem> $items
     *
     * @return list<array{string, string, string}> name, region and end
     */
    private static function ends(array $items): array
    {
        return array_map(static fn (TimelineItem $item): array => [$item->name, $item->region, $item->end->toInstant(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM)], $items);
    }

    public function testRunningEventsOfEachServer(): void
    {
        $items = $this->eventReader(self::fixture())->read();

        $this->assertSame([
            ["Lucky Carrot's Games of Wonder", 'SEA', '2027-01-07T06:00:00+08:00'],
            ["Lucky Carrot's Games of Wonder", 'US_EU', '2027-01-06T17:00:00-05:00'],
            // Ends when its shop opens, not when the shop closes
            ['Contingency Contract', 'SEA', '2027-01-04T17:00:00+08:00'],
            ['Contingency Contract', 'US_EU', '2027-01-04T17:00:00-05:00'],
        ], self::ends($items));
        $this->assertStringEndsWith('/activity/activity_tab_bg_cardgame_1.png', (string) $items[0]->imageUrl);
        $this->assertNull($items[2]->imageUrl);
        $this->assertSame(['Step right up! Win prizes.', 'Step right up! Win prizes.', null, null], array_column($items, 'description'));
    }

    public function testTheLargeTableOfTheNamesIsReadOnlyForANewEvent(): void
    {
        $known = static fn (string $key, string $name): TimelineEntry => new TimelineEntry('ake', new TimelineItem(TimelineKind::Event, $key, $name, TimelineDate::fromTimestamp(0), TimelineDate::fromTimestamp(0), description: 'About ' . $name));

        $fixture = self::fixture();
        $this->eventReader($fixture, $known('activity_cardgame_v1d7', 'Lucky Carrot'))->read();
        $this->assertContains(self::TEXTS, $fixture->requestedPaths);

        $fixture = self::fixture();
        $items = $this->eventReader($fixture, $known('activity_cardgame_v1d7', 'Lucky Carrot'), $known('activity_contract', 'Contract'))->read();
        $this->assertNotContains(self::TEXTS, $fixture->requestedPaths);
        $this->assertSame(['Lucky Carrot', 'Lucky Carrot', 'Contract', 'Contract'], array_column($items, 'name'));
        $this->assertSame('About Contract', $items[2]->description);
    }

    public function testBannersCloseAtTheTimeOfTheTablesWhenTheyHaveIt(): void
    {
        $irminsul = new EndfieldIrminsulFixture([
            EndfieldIrminsulFixture::BANNER_CHARACTERS => [
                EndfieldIrminsulFixture::banner(10018, '1.7.3', '2026-12-16 12:00:00', '2027-01-06 16:59:59', ['Rossi'], 'RE-Factor Headhunting'),
                EndfieldIrminsulFixture::banner(10019, '2.0.1', '2027-01-07 11:00:00 UTC+8', '2027-01-28 11:59:59', ['Warfarin']),
            ],
            EndfieldIrminsulFixture::BANNER_WEAPONS => [
                EndfieldIrminsulFixture::banner(20005, '1.2.2', '2026-05-14 12:00:00', '2026-06-04 16:59:59', ['Forgeborn Scathe']),
                EndfieldIrminsulFixture::banner(20018, '1.7.3', '2026-12-16 12:00:00', '2027-01-06 16:59:59', ['Lupine Scarlet'], 'RE-Factor Issue'),
            ],
        ]);

        $catalog = new AkeCatalog(new ArrayAdapter());
        $catalog->save(['version' => null, 'built_at' => null, 'pools' => [], 'items' => [
            'chr_0018_rossi' => ['id' => 'chr_0018_rossi', 'name' => 'Rossi', 'rarity' => 6, 'type' => AkeCatalog::TYPE_CHAR],
            'wpn_lupine' => ['id' => 'wpn_lupine', 'name' => 'Lupine Scarlet', 'rarity' => 6, 'type' => AkeCatalog::TYPE_WEAPON],
        ]]);

        $items = new AkeBannerReader(new AkeDataClient(self::fixture()->client()), $irminsul->irminsulClient(), EndfieldIrminsulFixture::normalizer(), new NullLogger(), $catalog)->read();

        $this->assertSame([
            ['Rossi', 'SEA', '2027-01-07T06:00:00+08:00'],
            ['Warfarin', 'SEA', '2027-01-28T11:59:59+08:00'],
            ['Rossi', 'US_EU', '2027-01-06T17:00:00-05:00'],
            ['Warfarin', 'US_EU', '2027-01-28T11:59:59-05:00'],
            // The weapons of a Joint banner open with it, and not with their own time id
            ['Forgeborn Scathe', 'SEA', '2026-06-05T06:00:00+08:00'],
            ['Lupine Scarlet', 'SEA', '2027-01-07T06:00:00+08:00'],
            ['Forgeborn Scathe', 'US_EU', '2026-06-04T17:00:00-05:00'],
            ['Lupine Scarlet', 'US_EU', '2027-01-06T17:00:00-05:00'],
        ], self::ends($items));
        $this->assertSame('RE-Factor Headhunting', $items[0]->label);
        $this->assertSame([['item_id' => 'chr_0018_rossi', 'name' => 'Rossi']], $items[0]->featured);
        $this->assertSame([['item_id' => null, 'name' => 'Warfarin']], $items[1]->featured);
        $this->assertSame([['item_id' => 'wpn_lupine', 'name' => 'Lupine Scarlet']], $items[5]->featured);
        // The opening of a version is the same instant for everybody, the other ones are not
        $start = static fn (TimelineItem $item): string => $item->start->toInstant(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
        $this->assertSame(['2026-12-16T12:00:00+08:00', '2027-01-07T11:00:00+08:00', '2026-12-16T12:00:00-05:00', '2027-01-07T11:00:00+08:00'], array_map($start, array_slice($items, 0, 4)));
    }
}
