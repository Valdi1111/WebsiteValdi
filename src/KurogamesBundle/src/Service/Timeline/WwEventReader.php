<?php

namespace App\KurogamesBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Service\Timeline\NoticePeriodParser;
use App\GamesBundle\Service\Timeline\NoticeText;
use App\GamesBundle\Service\Timeline\TimelineReaderInterface;

/**
 * Events of Wuthering Waves from its in-game notices. An event has a notice from about a day before it starts, and the next
 * ones are in the patch notes of the version, except the weeks with double drops.
 *
 * An event can outlast its version. The patch notes are then the ones of the next version, which do not tell when it
 * started: its notice is not read, and the entry that is already stored stays.
 */
class WwEventReader implements TimelineReaderInterface
{
    /** Heading of a group of events in the patch notes: their names are in the lines below, in no fixed form */
    private const string GROUP = '/^(?:[\w-]+ )*Events?$|^Limited-Time Only$/i';

    public function __construct(
        private readonly WwNoticeClient $client,
        private readonly NoticePeriodParser $parser,
    ) {
    }

    public function getProvider(): string
    {
        return 'kurogames';
    }

    public function getGame(): string
    {
        return 'ww';
    }

    public function getKinds(): array
    {
        return [TimelineKind::Event];
    }

    public function read(): array
    {
        ['notices' => $notices, 'patch_notes' => $patchNotes, 'versions' => $versions] = $this->client->fetch();

        $items = [];
        foreach ($notices as ['title' => $title, 'is_banner' => $isBanner, 'image_url' => $imageUrl, 'lines' => $lines]) {
            $text = $isBanner ? null : NoticeText::after($lines, 'Duration');
            $name = self::findName($title) ?? (preg_match('/"([^"]+)"/', $title, $match) ? $match[1] : $title);
            $period = $text !== null ? $this->parser->parse($text, $title, $versions) : null;
            if ($period !== null) {
                $items[$name] = new TimelineItem(TimelineKind::Event, $period->keyOf($name), $name, $period->start, $period->end, imageUrl: $imageUrl);
            }
        }

        $name = null;
        foreach ($patchNotes as $line) {
            if (str_starts_with($line, '[')) {
                $name = self::findName($line);
                continue;
            }
            $text = $name !== null && !isset($items[$name]) ? NoticeText::after([$line], 'Duration') : null;
            if ($text === null) {
                continue;
            }
            $period = $this->parser->parse($text, $name, $versions);
            if ($period !== null) {
                $items[$name] = new TimelineItem(TimelineKind::Event, $period->keyOf($name), $name, $period->start, $period->end);
            }
            $name = null;
        }

        return array_values($items);
    }

    /**
     * "[Traces of the Past] Leisure Event", "[Special Events] [Cubie Wars] Leisure Event".
     */
    private static function findName(string $title): ?string
    {
        return preg_match('/^(?:\[[^\]]+\]\s*)*\[([^\]]+)\]/', $title, $match) && !preg_match(self::GROUP, $match[1]) ? $match[1] : null;
    }
}
