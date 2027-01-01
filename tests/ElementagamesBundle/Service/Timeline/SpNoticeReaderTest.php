<?php

namespace App\Tests\ElementagamesBundle\Service\Timeline;

use App\ElementagamesBundle\Service\Timeline\SpNoticeReader;
use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Service\Timeline\NoticePeriodParser;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Reduced from the in-game notices of 2027-01-01.
 */
class SpNoticeReaderTest extends TestCase
{
    public function testEventsAndBanners(): void
    {
        $notice = static fn (int $id, string $title, string $text, int $type = 2, int $endType = 2): array => [
            'noticeId' => $id, 'noticeType' => $type, 'endTimeType' => $endType, 'endTime' => 1799060400000, 'pushTime' => 1797217200000, 'isDelete' => 0,
            'contentList' => [
                ['languageType' => 'zh_CN', 'shortTitle' => '限时', 'noticeContent' => '<Title2>◇ 活动时间</>'],
                ['languageType' => 'en_US', 'shortTitle' => $title, 'noticeContent' => '<Title1>' . $title . "</>\n" . $text],
            ],
        ];
        $duration = static fn (string $period): string => "<Title2>◇ Event Duration</>\n<Text>◆ " . $period . "</>\n<Text>◆ The exact times for different regions are subject to the in-game display.</>\n";
        $client = new MockHttpClient(function (string $method, string $url) use ($notice, $duration): JsonMockResponse {
            $this->assertSame('https://pd-release-eu-notice.silverpalacegame.com/1.0/Release?userPlatform=windows_oversea_release&language=en_US', $url);

            return new JsonMockResponse(['code' => 20000, 'ret' => ['data' => [
                $notice(552, 'Limited-Time Repertoire "The Ant\'s Revenge" Now Open', $duration('From server launch until 2027/01/04 11:59:59 (server time).') . "<Title2>◇ Rate-Up Characters</>\n<Text>◆ Limited 5-star character \"Cinderella\" and 4-star characters \"Bentham\", \"Argos\", and \"Firtho\"</>"),
                $notice(564, 'Limited-Time Monologue "Her Heart, the Flames Within" Now Open', $duration('From server launch until 2027/01/04 11:59:59 (server time).') . "<Title2>◇ Rate-Up Motives</>\n<Text>◆ Limited 5-star Motive \"The Burning Stone Mystery\" and 4-star Motives \"The Office Mystery\"</>"),
                $notice(585, '"Handbook to Short Jaunts" Event Details', $duration('2026/12/31 04:00:00 (Server Time) – 2027/01/14 03:59:59 (Server Time)') . "<Title2>◇ Event Rewards</>\n<Text>◆ Judgement Shot ×10</>"),
                $notice(563, '"Starlight Gleaning" Event Details', "<Text>Dear Detective,</>\n<Text>Draw rewards with Gleamdrift Keys.</>\n" . $duration('From the Version 1.0 update until 2027/01/25 05:59:59 (UTC+8).')),
                // The shop, a mail, a notice without an end, and the other tab
                $notice(553, 'New Discount Packs Overview', $duration('From the Version 1.0 update until 2027/01/25 05:59:59 (UTC+8).')),
                $notice(580, 'Special Supplies: Stabiliser', "<Title2>◇ Distribution Period</>\n<Text>◆ 2026/12/16 20:00 (UTC+8) – until the commencement of version update maintenance</>"),
                $notice(547, 'Official Website and Social Media', $duration('2026/12/31 04:00:00 – 2027/01/14 03:59:59'), endType: 1),
                $notice(588, 'Fixes and Optimizations', $duration('2026/12/31 04:00:00 – 2027/01/14 03:59:59'), 1),
            ]]]);
        }, 'https://pd-release-eu-notice.silverpalacegame.com');

        $items = new SpNoticeReader($client, new NoticePeriodParser(new MockClock('2027-01-01 12:00:00 UTC'), new NullLogger()))->read();

        $this->assertSame([null, null, 'Rewards: Judgement Shot ×10', 'Draw rewards with Gleamdrift Keys.'], array_column($items, 'description'));
        $this->assertSame([[['item_id' => null, 'name' => 'Cinderella']], [['item_id' => null, 'name' => 'The Burning Stone Mystery']], [], []], array_column($items, 'featured'));
        $europe = new \DateTimeZone('+01:00');
        $this->assertSame([
            ['banner', 'character', '552', 'Cinderella', 'The Ant\'s Revenge', '2026-12-14 04:00', '2027-01-04 11:59'],
            ['banner', 'weapon', '564', 'The Burning Stone Mystery', 'Her Heart, the Flames Within', '2026-12-14 04:00', '2027-01-04 11:59'],
            ['event', null, '585', 'Handbook to Short Jaunts', null, '2026-12-31 04:00', '2027-01-14 03:59'],
            ['event', null, '563', 'Starlight Gleaning', null, '2026-12-14 04:00', '2027-01-24 22:59'],
        ], array_map(static fn (TimelineItem $item): array => [
            $item->kind->value, $item->category, $item->key, $item->name, $item->label,
            $item->start->toInstant($europe)->setTimezone($europe)->format('Y-m-d H:i'),
            $item->end->toInstant($europe)->setTimezone($europe)->format('Y-m-d H:i'),
        ], $items));
    }
}
