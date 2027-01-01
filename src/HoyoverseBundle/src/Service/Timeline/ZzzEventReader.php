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
 * Events of Zenless Zone Zero from the in-game notice of the version, which lists the ones of the whole version from its
 * first day. The HoYoLAB calendar has a third of them.
 */
class ZzzEventReader implements TimelineReaderInterface
{
    /** The notice says "about five hours" */
    private const int MAINTENANCE = 5 * 3600;

    /** Trial of the agent of a channel: it lasts as long as the channel */
    private const string AGENT_TRIAL = 'Potential Hypothesis';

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
        return 'zzz';
    }

    public function getKinds(): array
    {
        return [TimelineKind::Event];
    }

    public function read(): array
    {
        $notices = $this->client->fetch('zzz');
        $notice = null;
        $version = null;
        foreach ($notices as $candidate) {
            if (preg_match('/\bVersion (\d+\.\d+)\b.*Update Announcement/', $candidate->title, $match) && ($version === null || version_compare($match[1], $version, '>'))) {
                [$notice, $version] = [$candidate, $match[1]];
            }
        }
        if ($notice === null) {
            throw new \RuntimeException('The notice of the version is missing.');
        }

        $versions = $this->findVersion($notice, $version);
        $images = self::findImages($notices);

        $events = self::findEvents($notice);
        foreach ($notices as $candidate) {
            if (preg_match('/^Version [\d.]+ (New Eridu City Fund) Details$/', $candidate->title, $match)) {
                $events[$match[1]] = ['period' => NoticeText::after($candidate->lines, 'Event Duration') ?? '', 'description' => NoticeText::before($candidate->lines, 'Event Duration')];
                $images[self::normalize($match[1])] = $candidate->imageUrl;
            }
        }

        $items = [];
        foreach ($events as $name => ['period' => $text, 'description' => $description]) {
            $period = str_starts_with($name, self::AGENT_TRIAL) ? null : $this->parser->parse($text, $name, $versions);
            if ($period !== null) {
                $items[] = new TimelineItem(TimelineKind::Event, $period->keyOf($name), $name, $period->start, $period->end, imageUrl: $images[self::normalize($name)] ?? null, description: $description);
            }
        }

        return $items;
    }

    /**
     * The entries of "7. New Events" and "8. New Gameplay". Each one starts with its name after a bullet, and so does
     * every line of its details.
     *
     * @return array<string, array{period: string, description: ?string}> by name
     */
    private static function findEvents(HoyoverseNotice $notice): array
    {
        $events = [];
        $inside = false;
        $name = null;
        $start = 0;
        foreach ($notice->lines as $i => $line) {
            if (preg_match('/^\d+\. |^\[/', $line)) {
                $inside = (bool) preg_match('/^\d+\. New (?:Events|Gameplay)\b/', $line);
            } elseif ($inside && preg_match('/^•\s*(.+)$/u', $line, $match)) {
                [$name, $start] = [$match[1], $i + 1];
            } elseif ($inside && $name !== null && ($period = NoticeText::after([$line], 'Event Duration')) !== null) {
                // The modes have their details after the requirements
                $next = array_slice($notice->lines, $i + 1, 4);
                $events[$name] = [
                    'period' => $period,
                    'description' => NoticeText::sentences(array_slice($notice->lines, $start, $i - $start)) ?? NoticeText::sentences([NoticeText::after($next, 'Gameplay Details') ?? '']),
                ];
                $name = null;
            }
        }

        return $events;
    }

    private function findVersion(HoyoverseNotice $notice, string $version): GameVersions
    {
        $start = $this->parser->parseDate(NoticeText::after($notice->lines, 'Update Start Time') ?? '');
        $line = array_find($notice->lines, static fn (string $line): bool => (bool) preg_match('/\bwill run for\b.*\bending on\b/', $line)) ?? '';
        $end = $this->parser->parseDate(strstr($line, 'ending on') ?: '');

        return new GameVersions([$version => [
            'start' => $start !== null ? TimelineDate::fromTimestamp($start->toInstant(new \DateTimeZone('UTC'))->getTimestamp() + self::MAINTENANCE) : null,
            'end' => $end,
        ]]);
    }

    /**
     * Each event has a notice of its own only while it runs, with the picture.
     *
     * @param list<HoyoverseNotice> $notices
     *
     * @return array<string, ?string> by normalized name
     */
    private static function findImages(array $notices): array
    {
        $images = [];
        foreach ($notices as $notice) {
            if (preg_match('/^(.+) Event Details$/', $notice->title, $match)) {
                $images[self::normalize($match[1])] = $notice->imageUrl;
            }
        }

        return $images;
    }

    /**
     * The two notices do not use the same quotes.
     */
    private static function normalize(string $name): string
    {
        return mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', ' ', ' ' . $name . ' '));
    }
}
