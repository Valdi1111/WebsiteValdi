<?php

namespace App\Tests\PerfectworldBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Service\Timeline\NoticePeriodParser;
use App\PerfectworldBundle\Service\Timeline\NteEventReader;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Reduced from the in-game notices of 2027-01-01.
 */
class NteEventReaderTest extends TestCase
{
    private const string UPDATE = <<<'TEXT'
        <bold>[Maintenance & Compensation]</>
        ● Maintenance Period: Dec 23, 2026, 06:00 – 11:00 (UTC+8)
        1. New Character & Arc
        ● New Limited S-Class Character: Nitsa
        Available: Dec 23 (after update) – Jan 13, 05:59 (UTC+8)
        6. New Events
        ● "Anomaly Rumble" Limited-Time Event
        Duration: Dec 23 (after update) – Feb 3, 05:59 (UTC+8)
        Details: Hethereau's strongest Anomaly.
        ● "Stamina Recharge" Limited-Time Event
        Event Duration: Dec 28, 05:00 – Jan 11, 04:59 (server time)
        Details: Spend City Stamina at 2x efficiency.
        ● "Fortune's Bounty" Limited-Time Event
        Duration: Dec 23 (after update) – Feb 3, 05:59 (server time)
        ● "Circle Gifts" Login Event
        Duration: Feb 3 (after update) – Mar 17, 05:59 (UTC+8)
        7. Other Updates
        ● Version 1.6 "Circle Bounty" Overview
        Available: Dec 23 (after update) – Feb 2, 23:59 (UTC+8)
        TEXT;

    public function testEventsOfTheNoticesAndOfTheUpdate(): void
    {
        $notice = static fn (string $title, string $text): array => [
            'Id' => 1, 'NoticeTitle' => $title, 'NoticeContent' => [
                ['Type' => 'Image', 'Content' => ['ImgUrl' => 'https://plist2-yhglo.perfectworld.com/notice_test5/140en.jpg']],
                ['Type' => 'Text', 'Content' => ['DisplayText' => $text]],
            ],
        ];
        $client = new MockHttpClient(new JsonMockResponse([
            $notice('"Theory of Fluidity" Limited Board', "● Available\nDec 23, 2026 (after update) – Jan 13, 2027, 05:59 (UTC+8)"),
            $notice('"Anomaly Rumble" Limited-Time Event', "● <bold>Duration</>\nDec 23 (after update) – Feb 3, 05:59 (UTC+8)\n● Details\nTake part to earn the Dazzling Card."),
            $notice('"Circle Gifts" Login Event', "● Duration\nDec 23 (after update) – Feb 3, 05:59 (UTC+8)"),
            $notice('Fishing Frenzy Limited-Time Event', "● Duration\nJan 4, 05:00 – Jan 18, 05:59 (server time)"),
            $notice('Version 1.6 "Crimson Vows and Final Bows" Update Notice', self::UPDATE),
            $notice('NTE V1.6 Fan Creation Event', "Event Timeline\nSubmission Period: Dec 17, 2026 – Jan 24, 2027, 23:59 (UTC+8)"),
            $notice('NTE V1.5 Fan Creation Event', 'Submission: November 5, 2026 – December 13, 2026, 23:59 (UTC+8)'),
            $notice('Share Community Page, Get 20,000 Fons!', 'This event is permanent.'),
        ]), 'https://plist-yhglo.perfectworld.com');

        $items = new NteEventReader($client, new NoticePeriodParser(new MockClock('2027-01-01 12:00:00 UTC'), new NullLogger()))->read();

        $descriptions = array_column($items, 'description', 'name');
        $this->assertSame('Take part to earn the Dazzling Card.', $descriptions['Anomaly Rumble']);
        $this->assertSame('Spend City Stamina at 2x efficiency.', $descriptions['Stamina Recharge']);
        $europe = new \DateTimeZone('+01:00');
        $this->assertSame([
            'anomaly rumble|2026-12-23' => ['Anomaly Rumble', '2026-12-23 04:00', '2027-02-02 22:59', true],
            'circle gifts|2026-12-23' => ['Circle Gifts', '2026-12-23 04:00', '2027-02-02 22:59', true],
            'fishing frenzy|2027-01-04' => ['Fishing Frenzy', '2027-01-04 05:00', '2027-01-18 05:59', true],
            'nte v1.6 fan creation event|2026-12-17' => ['NTE V1.6 Fan Creation Event', '2026-12-16 17:00', '2027-01-24 16:59', true],
            'nte v1.5 fan creation event|2026-11-05' => ['NTE V1.5 Fan Creation Event', '2026-11-04 17:00', '2026-12-13 16:59', true],
            // Only in the notice of the update: an event not started yet, the next run of one that is there, the pass
            'stamina recharge|2026-12-28' => ['Stamina Recharge', '2026-12-28 05:00', '2027-01-11 04:59', false],
            // It ends with the version, at the same instant on every server
            'fortune\'s bounty|2026-12-23' => ['Fortune\'s Bounty', '2026-12-23 04:00', '2027-02-02 22:59', false],
            'circle gifts|2027-02-03' => ['Circle Gifts', '2027-02-03 04:00', '2027-03-16 22:59', false],
            'circle bounty|2026-12-23' => ['Circle Bounty', '2026-12-23 04:00', '2027-02-02 16:59', false],
        ], array_column(array_map(static fn (TimelineItem $item): array => [
            $item->key,
            [$item->name, $item->start->toInstant($europe)->setTimezone($europe)->format('Y-m-d H:i'), $item->end->toInstant($europe)->setTimezone($europe)->format('Y-m-d H:i'), $item->imageUrl !== null],
        ], $items), 1, 0));
    }
}
