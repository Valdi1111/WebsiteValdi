<?php

namespace App\HoyoverseBundle\Service\Timeline;

use App\GamesBundle\Entity\TimelineDate;
use App\GamesBundle\Model\Timeline\GameVersions;
use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Service\Timeline\NoticePeriodParser;
use App\GamesBundle\Service\Timeline\NoticeText;
use App\GamesBundle\Service\Timeline\TimelineReaderInterface;
use App\HoyoverseBundle\Model\Notice\HoyoverseNotice;

/**
 * Events of Genshin Impact from its in-game notices, which appear about two days before an event starts. The HoYoLAB
 * calendar has fewer events, and gives their dates only once they have started.
 *
 * A period with a name of its own that closes before its event is an entry too, such as "Stygian Onslaught: Disturbance
 * Outbreak".
 */
class GiEventReader implements TimelineReaderInterface
{
    /** Tabs of the notices: events, and Miliastra Wonderland */
    private const array TYPES = [1, 26];

    /** Events. The wishes have "2" */
    private const string TAG_EVENT = '3';

    private const int HOUR = 3600;
    private const int MAINTENANCE = 5 * self::HOUR;

    /** The notices do not say when a version ends, and every version lasts as long */
    private const int VERSION = 42 * 24 * self::HOUR;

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
        return 'gi';
    }

    public function getKinds(): array
    {
        return [TimelineKind::Event];
    }

    public function read(): array
    {
        $notices = $this->client->fetch('gi');
        [$versions, $versionEnd] = $this->findVersions($notices);

        $items = [];
        foreach ($notices as $notice) {
            if (!in_array($notice->type, self::TYPES, true) || $notice->tag !== self::TAG_EVENT) {
                continue;
            }

            $lines = self::periodLines($notice);
            $name = preg_replace('/^"([^"]+)"(?: Is Now Open!)?$/', '$1', $notice->subtitle);
            // Without a line for the whole event, it goes from its first phase to the last one
            $whole = array_find($lines, static fn (string $line): bool => (bool) preg_match('/^(?:Overall )?Event (?:Duration|Period)\s*:/', $line));
            $period = $lines !== [] ? $this->parser->parse($whole ?? implode("\n", $lines), $name, $versions) : null;
            if ($period === null) {
                continue;
            }
            $description = self::describe($notice);
            $items[] = new TimelineItem(TimelineKind::Event, (string) $notice->id, $name, $period->start, $versionEnd !== null ? $period->end->cutAt($versionEnd) : $period->end, imageUrl: $notice->imageUrl, description: $description);

            foreach ($lines as $line) {
                if ($line === $whole || !preg_match('/^(?<label>[^:\d]+):\s*(?<period>.+)$/u', $line, $match)) {
                    continue;
                }
                $part = $this->parser->parse($match['period'], $name, $versions);
                if ($part !== null && $part->end->toInstant(new \DateTimeZone('UTC')) < $period->end->toInstant(new \DateTimeZone('UTC'))) {
                    $items[] = new TimelineItem(
                        TimelineKind::Event,
                        sprintf('%d:%s', $notice->id, mb_strtolower($match['label'])),
                        sprintf('%s: %s', $name, $match['label']),
                        $part->start,
                        $part->end,
                        imageUrl: $notice->imageUrl,
                        description: $description,
                    );
                }
            }
        }

        return $items;
    }

    /**
     * What is before the first heading, or the first line of "〓Event Details〓".
     */
    private static function describe(HoyoverseNotice $notice): ?string
    {
        $headings = array_filter($notice->lines, static fn (string $line): bool => str_starts_with($line, '〓'));
        $details = array_find_key($headings, static fn (string $line): bool => str_contains($line, 'Details'));

        return NoticeText::sentences(array_slice($notice->lines, 0, array_key_first($headings)))
            ?? ($details !== null ? NoticeText::sentences(array_slice($notice->lines, $details + 1, 1)) : null);
    }

    /**
     * What is under the heading with the period: "〓Event Duration〓", "〓Specified Duration〓", "〓Season Duration〓".
     *
     * @return list<string>
     */
    private static function periodLines(HoyoverseNotice $notice): array
    {
        $lines = null;
        foreach ($notice->lines as $line) {
            if (str_starts_with($line, '〓')) {
                if ($lines !== null) {
                    break;
                }
                $lines = str_contains($line, 'Duration') ? [] : null;
            } elseif ($lines !== null && !str_starts_with($line, '※')) {
                $lines[] = $line;
            }
        }

        return $lines ?? [];
    }

    /**
     * From the maintenance of the running version: that version, the ones before it with the same first number, and the
     * start of the next one.
     *
     * @param list<HoyoverseNotice> $notices
     *
     * @return array{GameVersions, ?TimelineDate} the versions, and the end of the running one
     */
    private function findVersions(array $notices): array
    {
        $current = null;
        $maintenance = null;
        foreach ($notices as $notice) {
            if (!preg_match('/\bVersion (\d+\.\d+)\b.*Update Details/', $notice->title, $match) || ($current !== null && version_compare($match[1], $current, '<='))) {
                continue;
            }
            $line = array_find($notice->lines, static fn (string $line): bool => str_contains($line, 'maintenance begins'));
            $date = $line !== null ? $this->parser->parseDate($line) : null;
            if ($date !== null) {
                [$current, $maintenance] = [$match[1], $date->toInstant(new \DateTimeZone('UTC'))->getTimestamp()];
            }
        }
        if ($current === null) {
            return [new GameVersions(), null];
        }

        [$major, $minor] = array_map(intval(...), explode('.', $current));
        $versions = [];
        for ($i = 0; $i <= $minor; ++$i) {
            $start = $maintenance - ($minor - $i) * self::VERSION;
            $versions[$major . '.' . $i] = [
                'start' => TimelineDate::fromTimestamp($start + self::MAINTENANCE),
                'end' => TimelineDate::fromTimestamp($start + self::VERSION - 1),
            ];
        }
        $next = ['start' => TimelineDate::fromTimestamp($maintenance + self::VERSION + self::MAINTENANCE), 'end' => null];

        return [new GameVersions($versions + [$major . '.' . ($minor + 1) => $next, ($major + 1) . '.0' => $next]), $versions[$current]['end']];
    }
}
