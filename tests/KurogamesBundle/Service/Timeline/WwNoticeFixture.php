<?php

namespace App\Tests\KurogamesBundle\Service\Timeline;

use App\GamesBundle\Service\Timeline\NoticePeriodParser;
use App\KurogamesBundle\Service\Timeline\WwNoticeClient;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * The in-game notices of Wuthering Waves, reduced from the ones of 2027-01-01.
 */
final class WwNoticeFixture
{
    private const string PATCH_NOTES = <<<'HTML'
        <p>[Maintenance Time &amp; Compensation Details]</p>
        <p>✦Maintenance Time: 2026-12-22 04:00 - 2026-12-22 11:00 (UTC+8)</p>
        <p>✦New Stories✦</p><p>✦Duration: Permanently available after 2027-01-14 10:00 (server time)</p>
        <p>✦New Events &amp; Gameplay Features✦</p>
        <p>[Traces of the Past] Leisure Event</p><p>What is it like in the New Federation?</p><p>✦Duration: 2026-12-31 04:00 - 2027-01-14 03:59 (server time)</p>
        <p>[Mechsuit Prime] Combat Event</p><p>✦Duration: Permanently available after the Version 4.0 update.</p>
        <p>[Special Events] [Sync Simulation] Combat Event</p><p>Train with the Mechsuit.</p><p>✦Duration: 2027-01-14 10:00 - 2027-02-01 03:59 (server time)</p>
        <p>[Web Event]</p><p>✦Duration: 2027-01-20 04:00 - 2027-02-01 03:59 (UTC+8)</p>
        <p>[Gifts of Wilderness] 7-Day Login Event</p><p>✦Duration✦ Version 4.0 Update - 2027-02-01 03:59 (server time)</p>
        HTML;

    public static function parser(): NoticePeriodParser
    {
        return new NoticePeriodParser(self::clock(), new NullLogger());
    }

    public static function clock(string $now = '2027-01-01 12:00:00 UTC'): MockClock
    {
        return new MockClock($now);
    }

    /**
     * @param list<array{string, string}> $more title and content of other notices
     */
    public static function client(bool $withBanners = true, array $more = []): WwNoticeClient
    {
        $notice = static fn (string $title, string $content, int $category = 2): array => [
            'tabTitle' => $title, 'content' => $content, 'category' => $category, 'startTimeMs' => 1797883200000, 'endTimeMs' => 1801511999000, 'tabBanner' => 'https://aki-gm-resources-back.aki-game.net/notice.jpg',
        ];
        $banner = static fn (string $title, string $item, string $duration): array => $notice($title, '<p>During the event, 5-Star ' . $item . ', 4-Star Resonators: Chixia, Mortefi, and Lumi receive boosted drop rates!</p><p>✦Duration✦</p><p>' . $duration . '</p>', 3);

        $answer = [
            'game' => [
                $notice('Patch Notes for Version 4.0: Homebound, Into Twilight, Scars and All', self::PATCH_NOTES, 1),
                $notice('The "Back to Solaris" web event is live now! ', '<p>✦Duration✦</p><p>Version 4.0 Update - 2027-02-01 23:59 (UTC+8)</p>', 1),
                $notice('[Traces of the Past] Leisure Event', '<p>✦Duration✦</p><p>2026-12-31 04:00 - 2027-01-14 03:59 (server time)</p>'),
                $notice("[Bundles] \nLimited-Time Offer", '<p>✦Duration✦</p><p>After Version 4.0 Update.</p>'),
            ],
            'recommend' => !$withBanners ? [] : [
                $banner('[Night Drowned in Crimson] Featured Resonator Convene', 'Resonator: Anna', 'Version 4.0 update - 2027-01-14 09:59 (server time)'),
                $banner('[Take Flight in Spring] Featured Resonator Convene', 'Resonator: Aemeath', 'Version 4.0 update - 2027-01-14 09:59 (server time)'),
                $banner('[Nightmare\'s Desire] Featured Weapon Convene', 'Weapon: Nightmare\'s Desire', 'Version 4.0 update - 2027-01-14 09:59 (server time)'),
            ],
        ];

        foreach ($more as [$title, $content]) {
            $answer['game'][] = $notice($title, $content);
        }

        return new WwNoticeClient(new MockHttpClient(static fn (): JsonMockResponse => new JsonMockResponse($answer), 'https://aki-gm-resources-back-aws.aki-game.net'), self::parser());
    }
}
