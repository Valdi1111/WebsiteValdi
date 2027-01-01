<?php

namespace App\HoyoverseBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\GameVersions;
use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Service\Timeline\NoticePeriodParser;
use App\GamesBundle\Service\Timeline\NoticeText;
use App\GamesBundle\Service\Timeline\TimelineReaderInterface;
use App\HoyoverseBundle\Model\Notice\HoyoverseNotice;

/**
 * Events and supplies of Honkai Impact 3rd from its in-game notices. The main event of a version is often missing: it is
 * only named in the notice of the version, without dates.
 */
class Hi3NoticeReader implements TimelineReaderInterface
{
    private const int TYPE_EVENTS = 9000002;

    public function __construct(
        private readonly HoyoverseNoticeClient $client,
        private readonly NoticePeriodParser $parser,
    ) {
    }

    public function getProvider(): string
    {
        return 'hoyoverse';
    }

    public function getGame(): string
    {
        return 'hi3';
    }

    public function getKinds(): array
    {
        return [TimelineKind::Event, TimelineKind::Banner];
    }

    public function read(): array
    {
        $notices = $this->client->fetch('hi3');
        $versions = $this->findVersion($notices);

        $items = [];
        foreach ($notices as $notice) {
            $text = $notice->type === self::TYPE_EVENTS ? self::findPeriod($notice) : null;
            $period = $text !== null ? $this->parser->parse($text, $notice->title, $versions) : null;
            if ($period === null) {
                continue;
            }

            // Not the events that give "Supply Cards"
            $isSupply = (bool) preg_match('/\bsupply\b(?! cards?\b)/i', $notice->title);
            $items[] = new TimelineItem(
                kind: $isSupply ? TimelineKind::Banner : TimelineKind::Event,
                key: (string) $notice->id,
                name: $notice->subtitle !== '' ? $notice->subtitle : $notice->title,
                start: $period->start,
                end: $period->end,
                label: $isSupply ? trim(substr(strstr($notice->title, '|') ?: '', 1)) ?: null : null,
                imageUrl: $notice->imageUrl,
                description: NoticeText::before($notice->lines, '(?:Event )?Time\b'),
            );
        }

        return $items;
    }

    /**
     * The lines under the first "Time": one, or one for each stage of the event. The next "Time" are of the trial of the
     * battlesuit, or of the bundles of the shop.
     */
    private static function findPeriod(HoyoverseNotice $notice): ?string
    {
        $first = NoticeText::after($notice->lines, '(?:Event )?Time');
        if ($first === null) {
            return null;
        }

        $period = [];
        foreach (array_slice($notice->lines, array_search($first, $notice->lines, true) ?: 0) as $line) {
            if ($period !== [] && !str_contains($line, '~')) {
                break;
            }
            $period[] = $line;
        }

        return implode("\n", $period);
    }

    /**
     * The notice of the version has only its days: "Welcome to v9.2: ... (DEC 24, 2026 ~ FEB 25, 2027)!". The version is
     * out at 11:00 in Europe, at the same instant in America and two hours before in Asia, and its last day ends at 04:00
     * on each server.
     *
     * @param list<HoyoverseNotice> $notices
     */
    private function findVersion(array $notices): GameVersions
    {
        $versions = [];
        foreach ($notices as $notice) {
            if (!preg_match('/\bv(\d+\.\d+)\b.*Update Announcement/', $notice->title, $version)) {
                continue;
            }
            foreach ($notice->lines as $line) {
                if (preg_match('/\(([a-z]{3}[^~()]*?) ~ ([a-z]{3}[^~()]*)\)/i', $line, $days)) {
                    $period = $this->parser->parse(sprintf('11:00, %s (UTC+1) ~ 04:00, %s', $days[1], $days[2]), $notice->title);
                    $versions[$version[1]] = ['start' => $period?->start, 'end' => $period?->end];
                    break;
                }
            }
        }

        return new GameVersions($versions);
    }
}
