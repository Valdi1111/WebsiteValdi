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

        $planned = self::findPlanned($patchNotes);

        $items = [];
        foreach ($notices as ['title' => $title, 'is_banner' => $isBanner, 'image_url' => $imageUrl, 'lines' => $lines]) {
            $text = $isBanner ? null : NoticeText::after($lines, 'Duration');
            $name = self::findName($title) ?? (preg_match('/"([^"]+)"/', $title, $match) ? $match[1] : $title);
            $period = $text !== null ? $this->parser->parse($text, $title, $versions) : null;
            if ($period !== null) {
                $items[$name] = new TimelineItem(TimelineKind::Event, $period->keyOf($name), $name, $period->start, $period->end, imageUrl: $imageUrl, description: NoticeText::before($lines, 'Duration') ?? $planned[$name]['description'] ?? null);
            }
        }

        foreach (array_diff_key($planned, $items) as $name => ['period' => $text, 'description' => $description]) {
            $period = $this->parser->parse($text, $name, $versions);
            if ($period !== null) {
                $items[$name] = new TimelineItem(TimelineKind::Event, $period->keyOf($name), $name, $period->start, $period->end, description: $description);
            }
        }

        return array_values($items);
    }

    /**
     * The events of the patch notes: a line with the name, what it is about, and its "Duration".
     *
     * @param list<string> $patchNotes
     *
     * @return array<string, array{period: string, description: ?string}> by name
     */
    private static function findPlanned(array $patchNotes): array
    {
        $events = [];
        $name = null;
        $start = 0;
        foreach ($patchNotes as $i => $line) {
            if (str_starts_with($line, '[')) {
                [$name, $start] = [self::findName($line), $i + 1];
            } elseif ($name !== null && ($period = NoticeText::after([$line], 'Duration')) !== null) {
                $events[$name] = ['period' => $period, 'description' => NoticeText::sentences(array_slice($patchNotes, $start, $i - $start))];
                $name = null;
            }
        }

        return $events;
    }

    /**
     * "[Traces of the Past] Leisure Event", "[Special Events] [Cubie Wars] Leisure Event".
     */
    private static function findName(string $title): ?string
    {
        return preg_match('/^(?:\[[^\]]+\]\s*)*\[([^\]]+)\]/', $title, $match) && !preg_match(self::GROUP, $match[1]) ? $match[1] : null;
    }
}
