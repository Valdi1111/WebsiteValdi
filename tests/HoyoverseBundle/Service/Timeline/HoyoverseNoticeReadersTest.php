<?php

namespace App\Tests\HoyoverseBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Service\Timeline\NoticePeriodParser;
use App\HoyoverseBundle\Service\Timeline\GiEventReader;
use App\HoyoverseBundle\Service\Timeline\Hi3NoticeReader;
use App\HoyoverseBundle\Service\Timeline\HoyoverseNoticeClient;
use App\HoyoverseBundle\Service\Timeline\TotNoticeReader;
use App\HoyoverseBundle\Service\Timeline\ZzzEventReader;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Reduced from the in-game notices of 2027-01-01.
 */
class HoyoverseNoticeReadersTest extends TestCase
{
    /** @var list<string> */
    private array $urls = [];

    /**
     * @param list<array{id: int, title: string, subtitle?: string, banner?: string, content: string, type?: int, tag?: string, picture?: bool}> $notices
     */
    private function client(array $notices): HoyoverseNoticeClient
    {
        return new HoyoverseNoticeClient(new MockHttpClient(function (string $method, string $url) use ($notices): JsonMockResponse {
            $this->urls[] = $url;
            if (str_contains($url, '/getAnnList?')) {
                $tabs = [];
                foreach ($notices as $notice) {
                    $tabs[$notice['type'] ?? 1][] = ['ann_id' => $notice['id'], 'tag_label' => $notice['tag'] ?? '', 'start_time' => '2026-12-14 12:00:00', 'end_time' => '2027-01-27 07:00:00'];
                }

                return new JsonMockResponse(['retcode' => 0, 'data' => ['list' => array_map(static fn (int $type, array $list): array => ['type_id' => $type, 'list' => $list], array_keys($tabs), $tabs)]]);
            }

            $contents = ['list' => [], 'pic_list' => []];
            foreach ($notices as $notice) {
                $contents[($notice['picture'] ?? false) ? 'pic_list' : 'list'][] = [
                    'ann_id' => $notice['id'],
                    'title' => $notice['title'],
                    'subtitle' => $notice['subtitle'] ?? $notice['title'],
                    'banner' => $notice['banner'] ?? '',
                    'content' => $notice['content'],
                ];
            }

            return new JsonMockResponse(['retcode' => 0, 'data' => $contents]);
        }));
    }

    private static function parser(): NoticePeriodParser
    {
        return new NoticePeriodParser(new MockClock('2027-01-01 12:00:00 UTC'), new NullLogger());
    }

    private static function local(string $time): string
    {
        return sprintf('&lt;t class="t_lc" contenteditable="false"&gt;%s&lt;/t&gt;', $time);
    }

    /**
     * @param list<TimelineItem> $items
     *
     * @return array<string, array{string, string, string}> name, start and end in UTC of the European server, by key
     */
    private static function summary(array $items): array
    {
        $europe = new \DateTimeZone('+01:00');
        $utc = new \DateTimeZone('UTC');

        return array_column(array_map(static fn (TimelineItem $item): array => [
            $item->key,
            [$item->name, $item->start->toInstant($europe)->setTimezone($utc)->format('Y-m-d H:i'), $item->end->toInstant($europe)->setTimezone($utc)->format('Y-m-d H:i')],
        ], $items), 1, 0);
    }

    public function testEventsOfGenshinImpact(): void
    {
        $event = static fn (int $id, string $subtitle, string $content, int $type = 1, string $tag = '3'): array => [
            'id' => $id, 'title' => 'Event: ' . $subtitle, 'subtitle' => $subtitle, 'content' => $content, 'type' => $type, 'tag' => $tag, 'banner' => 'https://sdk.hoyoverse.com/' . $id . '.jpg',
        ];
        $client = $this->client([
            ['id' => 22090, 'title' => 'Version 7.3 "The World She Loves" Update Details', 'type' => 2, 'tag' => '11', 'content' => '<p>〓Update Schedule〓</p><p>Update maintenance begins &lt;t class="t_gl"&gt;2026/12/16 06:00&lt;/t&gt; and is estimated to take 5 hours.</p>'],
            $event(21168, 'Stygian Onslaught', '<p>〓Event Rewards〓</p><p>〓Event Duration〓</p><p>Event Details</p><p>Event Duration: ' . self::local('2026/12/23 10:00') . ' - ' . self::local('2027/01/26 03:59') . '</p><p>Disturbance Outbreak: ' . self::local('2026/12/23 10:00') . ' - ' . self::local('2027/01/02 03:59') . '</p><p>〓Eligibility〓</p><p>Until 2028/01/01 00:00</p><p>〓Event Details〓</p><p>● You must select a difficulty first.</p><p>● Difficulty.</p>'),
            $event(22055, 'Contest Season', '<p>〓Season Duration〓</p><p>Preparation Phase: After the Version 7.3 update – ' . self::local('2026/12/17 09:59') . '</p><p>Play Phase: ' . self::local('2026/12/17 10:00') . ' – ' . self::local('2027/01/26 03:59') . '</p><p>Showcase Phase: ' . self::local('2027/01/26 04:00') . ' – End of Version 7.3</p>', 26),
            $event(21971, '"Where Kristall Roots Run Deep"', '<p>Complete the missions to obtain Primogems ×400.</p><p>〓Specified Duration〓</p><p>After the Version 7.2 update – ' . self::local('2027/01/26 14:59') . '</p>'),
            $event(22053, 'Raiment Collection: Valor Unbound', '<p>〓Event Duration〓</p><p>After the Version 7.3 update – ' . self::local('2027/01/27 05:59') . '</p>', 26),
            // Without an end, without a duration, and a wish
            $event(21968, 'Across the Frozen Wilds', '<p>〓Event Duration〓</p><p>After the Version 7.2 update and until the end of the Version 7.x</p>'),
            $event(22040, 'Palace Maid\'s Discipline', '<p>〓Quest Start Time〓</p><p>Permanently available after the Version 7.3 update</p>'),
            $event(22047, 'Event Wish "Angel\'s Reverie"', '<p>〓Event Wish Duration〓</p><p>' . self::local('2027/01/05 18:00') . '—' . self::local('2027/01/26 14:59') . '</p>', tag: '2'),
        ]);

        $items = new GiEventReader($client, self::parser())->read();

        $this->assertSame([
            '21168' => ['Stygian Onslaught', '2026-12-23 09:00', '2027-01-26 02:59'],
            '21168:disturbance outbreak' => ['Stygian Onslaught: Disturbance Outbreak', '2026-12-23 09:00', '2027-01-02 02:59'],
            '22055' => ['Contest Season', '2026-12-16 03:00', '2027-01-26 21:59'],
            '22055:preparation phase' => ['Contest Season: Preparation Phase', '2026-12-16 03:00', '2026-12-17 08:59'],
            '22055:play phase' => ['Contest Season: Play Phase', '2026-12-17 09:00', '2027-01-26 02:59'],
            '21971' => ['Where Kristall Roots Run Deep', '2026-11-04 03:00', '2027-01-26 13:59'],
            // After the end of the version on this server
            '22053' => ['Raiment Collection: Valor Unbound', '2026-12-16 03:00', '2027-01-26 21:59'],
        ], self::summary($items));
        $this->assertSame('https://sdk.hoyoverse.com/21168.jpg', $items[0]->imageUrl);
        $descriptions = array_column($items, 'description', 'key');
        $this->assertSame('You must select a difficulty first.', $descriptions['21168']);
        $this->assertSame('You must select a difficulty first.', $descriptions['21168:disturbance outbreak']);
        $this->assertSame('Complete the missions to obtain Primogems ×400.', $descriptions['21971']);
        $this->assertStringStartsWith('https://sg-hk4e-api.hoyoverse.com/common/hk4e_global/announcement/api/getAnnList?', $this->urls[0]);
        $this->assertStringStartsWith('https://sg-hk4e-api-static.hoyoverse.com/common/hk4e_global/announcement/api/getAnnContent?', $this->urls[1]);
    }

    /**
     * The name of the version can come before its number, and the lines can have no space after the label.
     */
    public function testOtherFormsOfGenshinImpact(): void
    {
        $client = $this->client([
            ['id' => 1, 'title' => '"Hour of Ruin" Version 7.2 Update Details', 'type' => 2, 'content' => 'Update maintenance begins &lt;t class="t_gl"&gt;2026/11/04 06:00&lt;/t&gt; and'],
            ['id' => 2, 'title' => 'Version 7.3 "The World She Loves" Update Details', 'type' => 2, 'content' => 'Update maintenance begins &lt;t class="t_gl"&gt;2026/12/16 06:00&lt;/t&gt; and'],
            ['id' => 3, 'title' => 'Predictive Victory Dynamics', 'type' => 1, 'tag' => '3', 'content' => '〓Event Duration〓<br>Event Duration: After the Version 7.3 update ~ ' . self::local('2027/01/19 21:59') . '<br>Result Announcement: ' . self::local('2027/01/19 22:00') . ' ~ ' . self::local('2027/01/22 21:59')],
            ['id' => 4, 'title' => 'Starlight Voyage', 'type' => 26, 'tag' => '3', 'content' => '〓Event Duration〓<br>Event Duration:' . self::local('2026/12/30 10:00') . ' – ' . self::local('2027/01/14 03:59') . '<br>Quest Completion Period:' . self::local('2026/12/30 10:00') . ' – ' . self::local('2027/01/10 03:59')],
        ]);

        $this->assertSame([
            '3' => ['Predictive Victory Dynamics', '2026-12-16 03:00', '2027-01-19 20:59'],
            '4' => ['Starlight Voyage', '2026-12-30 09:00', '2027-01-14 02:59'],
            '4:quest completion period' => ['Starlight Voyage: Quest Completion Period', '2026-12-30 09:00', '2027-01-10 02:59'],
        ], self::summary(new GiEventReader($client, self::parser())->read()));
    }

    /**
     * The notices of the next version are there two days before it.
     */
    public function testEventsOfTheNextVersionOfGenshinImpact(): void
    {
        $maintenance = ['id' => 1, 'title' => 'Version 7.3 "The World She Loves" Update Details', 'type' => 2, 'content' => 'Update maintenance begins &lt;t class="t_gl"&gt;2026/12/16 06:00&lt;/t&gt; and'];
        foreach (['7.4', '8.0'] as $version) {
            $client = $this->client([$maintenance, ['id' => 2, 'title' => 'Next', 'type' => 1, 'tag' => '3', 'content' => '〓Event Duration〓<br>After the Version ' . $version . ' update – ' . self::local('2027/02/25 03:59')]]);

            $this->assertSame(['2' => ['Next', '2027-01-27 03:00', '2027-02-25 02:59']], self::summary(new GiEventReader($client, self::parser())->read()));
        }
    }

    public function testEventsOfZenlessZoneZero(): void
    {
        $client = $this->client([
            ['id' => 1373, 'title' => '<p style="white-space: pre-wrap;">Version 3.4 "The Finality of the Day" Update Announcement</p>', 'content' => <<<'HTML'
                <p>[Update Start Time]</p><p>2026/12/02 06:00 (UTC+8)</p><p>It will take about five hours to complete.</p>
                <p>※ Can be claimed until the end of Version 3.4. Please note that Version 3.4 will run for 42 days, ending on 2027/01/13 06:00 (UTC+8).</p>
                <p>6. New Outfits</p><p>• Robin: Cosmic Beat</p><p>Event Duration: After the Version 3.4 update – 2027/01/13 05:59 (UTC+8)</p>
                <p>7. New Events</p>
                <p>• Special Visitor</p><p>Log in to obtain the limited S-Rank Agent Robin!</p><p>Event Duration: After the Version 3.4 update – 2027/02/24 05:59 (UTC+8)</p>
                <p>• "En-Nah" Into Your Lap</p><p>Event Duration: 2026/12/23 10:00 (server time) – 2027/01/12 03:59 (server time)</p>
                <p>• Potential Hypothesis: Thundering Feather</p><p>Event Duration: After the Version 3.4 update – 2027/01/13 05:59 (UTC+8)</p>
                <p>8. New Gameplay</p>
                <p>• Enigma of the Labyrinth: Auction Tycoon</p><p>Event Duration: After the Version 3.4 update – until the end of Version 3.4</p><p>Gameplay Details:</p><p>• Auction Tycoon: Head to the Auction Center</p>
                <p>9. Others</p><p>• Shop</p><p>Event Duration: After the Version 3.4 update – 2027/01/13 05:59 (UTC+8)</p>
                HTML],
            ['id' => 1369, 'title' => '"\'En-Nah\' Into Your Lap" Event Details', 'banner' => 'https://sdk.hoyoverse.com/lap.jpg', 'content' => '<p>Event Duration</p><p>2026/12/23 10:00 (server time)</p>', 'picture' => true],
            ['id' => 1358, 'title' => 'Version 3.4 New Eridu City Fund Details', 'banner' => 'https://sdk.hoyoverse.com/fund.jpg', 'content' => '<p>Event Duration</p><p>After the Version 3.4 update – 2027/01/11 03:59 (server time)</p>'],
        ]);

        $items = new ZzzEventReader($client, self::parser())->read();

        $this->assertSame([
            'special visitor|2026-12-02' => ['Special Visitor', '2026-12-02 03:00', '2027-02-23 21:59'],
            '"en-nah" into your lap|2026-12-23' => ['"En-Nah" Into Your Lap', '2026-12-23 09:00', '2027-01-12 02:59'],
            'enigma of the labyrinth: auction tycoon|2026-12-02' => ['Enigma of the Labyrinth: Auction Tycoon', '2026-12-02 03:00', '2027-01-12 22:00'],
            'new eridu city fund|2026-12-02' => ['New Eridu City Fund', '2026-12-02 03:00', '2027-01-11 02:59'],
        ], self::summary($items));
        $this->assertSame([null, 'https://sdk.hoyoverse.com/lap.jpg', null, 'https://sdk.hoyoverse.com/fund.jpg'], array_column($items, 'imageUrl'));
        $this->assertSame(['Log in to obtain the limited S-Rank Agent Robin!', null, null, null], array_column($items, 'description'));
        // Its list leaves out most of the notices
        $this->assertCount(1, $this->urls);
    }

    public function testZenlessZoneZeroWithoutTheNoticeOfTheVersion(): void
    {
        $this->expectExceptionObject(new \RuntimeException('The notice of the version is missing.'));

        new ZzzEventReader($this->client([['id' => 1, 'title' => 'Fair Use Statement', 'content' => 'x']]), self::parser())->read();
    }

    public function testEventsAndSuppliesOfHonkaiImpact3rd(): void
    {
        $event = static fn (int $id, string $title, string $subtitle, string $content): array => ['id' => $id, 'title' => $title, 'subtitle' => $subtitle, 'content' => $content, 'type' => 9000002];
        $client = $this->client([
            ['id' => 20004935, 'title' => 'Alone in the Vast Beyond v9.2 Update Announcement', 'content' => '<p>Welcome to v9.2: Alone in the Vast Beyond (DEC 24, 2026 ~ FEB 25, 2027)!</p>', 'type' => 9000001],
            $event(20004971, 'Pure as Snow | Log in for 7 Days to get 2 Supply Cards!', 'Pure as Snow', '<p>She brings you her warmest wishes~</p><p>Pure as Snow</p><p>Log in for 7 days!</p><p>Time</p><p>04:00, JAN 1, 2027 ~ 04:00, JAN 28, 2027</p>'),
            $event(20004976, 'Limited-time Twitch Drops available!', 'Limited-time<br>Twitch Drops', '<p>Time: </p><p>18:00, DEC 24, 2026 ~ 18:00, JAN 21, 2027 (UTC+8)</p>'),
            $event(20004929, 'AstralOp Supply | Pull AstralOp Vita in this Supply!', 'AstralOp Supply', '<p>Time</p><p>After the v9.2 update ~ 12:00, FEB 5, 2027</p><p>Event Time</p><p>After the v9.2 update ~ 12:00, FEB 9, 2027</p>'),
            $event(20004926, 'Starry Wishes | Free Rank-up Stamps', 'Starry Wishes', '<p>Time</p><p>After the v9.2 update ~ before the v9.3 update</p>'),
            $event(20004900, 'Memories of Silver Sea', 'Memories of Silver Sea', '<p>Time</p><p>1. Exploration Stage: After the v9.2 update ~ 11:59, JAN 19</p><p>2. Prize-Claiming Stage: 12:00, JAN 19 ~ 04:00, FEB 24</p><p>Required Level</p><p>15 ~ 20</p>'),
        ]);

        $items = new Hi3NoticeReader($client, self::parser())->read();

        $this->assertSame([
            '20004971' => ['Pure as Snow', '2027-01-01 03:00', '2027-01-28 03:00'],
            '20004976' => ['Limited-time Twitch Drops', '2026-12-24 10:00', '2027-01-21 10:00'],
            '20004929' => ['AstralOp Supply', '2026-12-24 10:00', '2027-02-05 11:00'],
            '20004926' => ['Starry Wishes', '2026-12-24 10:00', '2027-02-25 03:00'],
            '20004900' => ['Memories of Silver Sea', '2026-12-24 10:00', '2027-02-24 03:00'],
        ], self::summary($items));
        $this->assertSame(['event', 'event', 'banner', 'event', 'event'], array_column(array_column($items, 'kind'), 'value'));
        $this->assertSame('She brings you her warmest wishes~ Log in for 7 days!', $items[0]->description);
        // The same instant in America
        $this->assertSame('2026-12-24 10:00', $items[2]->start->toInstant(new \DateTimeZone('-05:00'))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i'));
        $this->assertSame([null, null, 'Pull AstralOp Vita in this Supply!', null, null], array_column($items, 'label'));
    }

    public function testEventsAndBannersOfTearsOfThemis(): void
    {
        $event = static fn (int $id, string $title, string $content): array => ['id' => $id, 'title' => $title, 'content' => $content, 'type' => 7000024];
        $client = $this->client([
            $event(20004968, 'The Unfettered Journey Limited-Time Event Preview', '<p><img alt="" src="https://sdk.hoyoverse.com/journey.jpg"></p><p>✦ Event Period</p><p>' . self::local('2026/12/31 11:00:00') . ' - ' . self::local('2027/01/07 04:00:00') . '</p><p>✦ Event Details</p><p>Complete limited-time tasks.</p>'),
            $event(20004984, '✦ Rotation Shadow of Themis Update', '<p>✦ Event Period: </p><p>' . self::local('2026/12/25 11:00:00') . ' - ' . self::local('2027/01/08 11:00:00') . '</p>'),
            $event(20005020, '✦Birthday System Update✦', '<p>Starting ' . self::local('2027/01/01 00:00:00') . ', the Birthday System has been updated!</p>'),
        ]);

        $items = new TotNoticeReader($client, self::parser())->read();

        // One server, UTC+9
        $this->assertSame([
            '20004968' => ['The Unfettered Journey', '2026-12-31 02:00', '2027-01-06 19:00'],
            '20004984' => ['Rotation Shadow of Themis', '2026-12-25 02:00', '2027-01-08 02:00'],
        ], self::summary($items));
        $this->assertSame(['event', 'banner'], array_column(array_column($items, 'kind'), 'value'));
        $this->assertSame('https://sdk.hoyoverse.com/journey.jpg', $items[0]->imageUrl);
        $this->assertSame(['Complete limited-time tasks.', null], array_column($items, 'description'));
    }

    public function testNoticesThatCannotBeRead(): void
    {
        foreach ([new MockResponse('', ['http_code' => 500]), new JsonMockResponse(['retcode' => -1, 'message' => 'invalid', 'data' => null])] as $response) {
            try {
                new HoyoverseNoticeClient(new MockHttpClient([$response]))->fetch('zzz');
                $this->fail('The reading must fail');
            } catch (\RuntimeException $e) {
                $this->assertStringStartsWith('The in-game notices could not be read: ', $e->getMessage());
            }
        }
    }
}
