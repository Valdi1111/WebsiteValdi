<?php

namespace App\HoyoverseBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Service\Timeline\NoticePeriodParser;
use App\GamesBundle\Service\Timeline\NoticeText;
use App\GamesBundle\Service\Timeline\TimelineReaderInterface;

/**
 * Events and banners ("Shadow of Themis") of Tears of Themis from its in-game notices. They appear from one to eight days
 * before the start.
 */
class TotNoticeReader implements TimelineReaderInterface
{
    private const int TYPE_EVENTS = 7000024;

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
        return 'tot';
    }

    public function getKinds(): array
    {
        return [TimelineKind::Event, TimelineKind::Banner];
    }

    public function read(): array
    {
        $items = [];
        foreach ($this->client->fetch('tot') as $notice) {
            $text = $notice->type === self::TYPE_EVENTS ? NoticeText::after($notice->lines, 'Event Period') : null;
            $period = $text !== null ? $this->parser->parse($text, $notice->title) : null;
            if ($period === null) {
                continue;
            }

            $name = trim(preg_replace('/\s*(?:Limited-Time Event Preview|Event Preview|Preview|Update)$/', '', trim(str_replace('✦', '', $notice->title))));
            $items[] = new TimelineItem(
                kind: str_contains($name, 'Shadow of Themis') ? TimelineKind::Banner : TimelineKind::Event,
                key: (string) $notice->id,
                name: $name,
                start: $period->start,
                end: $period->end,
                imageUrl: $notice->imageUrl,
                description: NoticeText::after($notice->lines, 'Event Details') ?? NoticeText::before($notice->lines, 'Event Period'),
            );
        }

        return $items;
    }
}
