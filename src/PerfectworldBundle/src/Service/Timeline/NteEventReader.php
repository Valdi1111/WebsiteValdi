<?php

namespace App\PerfectworldBundle\Service\Timeline;

use App\GamesBundle\Entity\TimelineDate;
use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Service\Timeline\NoticePeriodParser;
use App\GamesBundle\Service\Timeline\NoticeText;
use App\GamesBundle\Service\Timeline\TimelineReaderInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Events of Neverness to Everness from its in-game notices, one public file for every server. The notice of an update
 * lists the events of the version, and each one has its own from some days before it starts.
 *
 * The ids of the notices are used again for other events.
 */
class NteEventReader implements TimelineReaderInterface
{
    private const string PATH = '/notice_test5/en/Notice/11/Notice.json';

    private const string PERIOD_HEADINGS = '(?:Event )?Duration|Available|Submission(?: Period)?';

    public function __construct(
        #[Target('perfectworld.notices.client')]
        private readonly HttpClientInterface $client,
        private readonly NoticePeriodParser $parser,
    ) {
    }

    public function getProvider(): string
    {
        return 'perfectworld';
    }

    public function getGame(): string
    {
        return 'nte';
    }

    public function getKinds(): array
    {
        return [TimelineKind::Event];
    }

    public function read(): array
    {
        try {
            $notices = $this->client->request('GET', self::PATH)->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw new \RuntimeException(sprintf('The in-game notices could not be read: %s', $e->getMessage()), 0, $e);
        }

        $items = [];
        $updates = [];
        foreach (array_filter($notices, is_array(...)) as $notice) {
            $title = NoticeText::line(is_string($notice['NoticeTitle'] ?? null) ? $notice['NoticeTitle'] : '');
            [$lines, $imageUrl] = self::readContent(is_array($notice['NoticeContent'] ?? null) ? $notice['NoticeContent'] : []);
            if (preg_match('/\b(?:Update|Patch|Maintenance)\b.*\bNot(?:ic)?es?\b/', $title)) {
                $updates[] = $lines;
                continue;
            }
            $name = self::findName($title);
            if ($name !== null && ($text = NoticeText::after($lines, self::PERIOD_HEADINGS)) !== null) {
                $items[] = $this->createItem($name, $text, NoticeText::after($lines, 'Details') ?? NoticeText::before($lines, 'Event Timeline|' . self::PERIOD_HEADINGS), $imageUrl);
            }
        }

        $own = array_filter($items);
        foreach ($updates as $lines) {
            $name = null;
            foreach ($lines as $i => $line) {
                // "● "Anomaly Rumble" Limited-Time Event", then its lines, until the next one or "7. Other Updates"
                if (preg_match('/^(?:●|\d+\.)\s*(.+)$/u', $line, $match)) {
                    $name = str_starts_with($line, '●') ? self::findName($match[1]) : null;
                } elseif ($name !== null && ($text = NoticeText::after([$line], self::PERIOD_HEADINGS)) !== null) {
                    $item = $this->createItem($name, $text, NoticeText::after(array_slice($lines, $i + 1, 2), 'Details'));
                    // The notice of the event is newer. An event that comes back does not overlap
                    $items[] = $item !== null && array_any($own, static fn (TimelineItem $other): bool => $other->name === $item->name && $other->overlaps($item->start, $item->end)) ? null : $item;
                    $name = null;
                }
            }
        }

        return self::cutAtUpdate(array_values(array_filter($items)));
    }

    /**
     * Some events that end with the version have "05:59 (server time)", the others "05:59 (UTC+8)" of the same day, which is
     * the start of the maintenance for everybody.
     *
     * @param list<TimelineItem> $items
     *
     * @return list<TimelineItem>
     */
    private static function cutAtUpdate(array $items): array
    {
        $asia = new \DateTimeZone('+08:00');

        return array_map(static fn (TimelineItem $item): TimelineItem => $item->withDates($item->start, array_reduce(
            array_filter($items, static fn (TimelineItem $other): bool => $other->end->toInstant($asia) == $item->end->toInstant($asia)),
            static fn (TimelineDate $end, TimelineItem $other): TimelineDate => $end->cutAt($other->end),
            $item->end,
        )), $items);
    }

    private function createItem(string $name, string $text, ?string $description, ?string $imageUrl = null): ?TimelineItem
    {
        $period = $this->parser->parse($text, $name);

        return $period !== null ? new TimelineItem(TimelineKind::Event, $period->keyOf($name), $name, $period->start, $period->end, imageUrl: $imageUrl, description: $description) : null;
    }

    /**
     * "Anomaly Rumble" Limited-Time Event, Version 1.6 "Circle Bounty" Guide (the pass of the season), Fishing Frenzy
     * Limited-Time Event. Null for the boards, the shop and the other notices.
     */
    private static function findName(string $title): ?string
    {
        if (!preg_match('/\bEvent\b|"Circle Bounty"/', $title)) {
            return null;
        }

        return preg_match('/"([^"]+)"/', $title, $match) ? $match[1] : preg_replace('/ (?:Limited-Time Event|Login Event|Event Details)$/', '', $title);
    }

    /**
     * @param list<mixed> $blocks
     *
     * @return array{list<string>, ?string} the text, and the first picture
     */
    private static function readContent(array $blocks): array
    {
        $texts = [];
        $imageUrl = null;
        foreach ($blocks as $block) {
            $text = $block['Content']['DisplayText'] ?? null;
            if (($block['Type'] ?? null) === 'Text' && is_string($text)) {
                $texts[] = $text;
            }
            $image = $block['Content']['ImgUrl'] ?? null;
            if ($imageUrl === null && is_string($image) && str_starts_with($image, 'https://')) {
                $imageUrl = $image;
            }
        }

        return [NoticeText::lines(implode("\n", $texts)), $imageUrl];
    }
}
