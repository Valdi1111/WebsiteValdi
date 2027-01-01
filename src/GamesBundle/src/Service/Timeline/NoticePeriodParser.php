<?php

namespace App\GamesBundle\Service\Timeline;

use App\GamesBundle\Entity\TimelineDate;
use App\GamesBundle\Model\Timeline\GameVersions;
use App\GamesBundle\Model\Timeline\NoticePeriod;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Reads when an event starts and ends in the text of its in-game notice. The notices also have times of their own, but
 * those say how long the notice is shown.
 *
 * The forms seen in the games:
 *  - dates: "2027/01/12 03:59", "2027-1-12 3:59:59", "04:00, JAN 1, 2027", "Jan 13, 2027, 05:59", also without the year
 *    ("12/29 04:00", the month first);
 *  - zones: "(UTC+8)", "(server time)", once for both dates when it is only after the second;
 *  - "Dec 23 (after update)";
 *  - versions: "After the Version 7.3 update", "the end of v9.2", "before the v9.3 update", "throughout the entirety of
 *    Version 7.3".
 */
class NoticePeriodParser
{
    private const string TOKENS = <<<'REGEX'
        ~
            (?: throughout | during ) \s+ (?: the\s+entirety\s+of\s+ )? (?: version\s+ | v ) (?<whole> \d+\.\d+ )
          | \b end \s+ of \s+ (?: the\s+ )? (?: version\s+ | v ) (?<end> \d+\.\w+ )
          | \b before \s+ (?: version\s+ | v ) (?<end_before> \d+\.\d+ ) \s+ ends
          | \b before \s+ (?: the\s+ )? (?: version\s+ | v ) (?<next> \d+\.\d+ ) \s+ update
          | \b (?: version\s+ | v ) (?<start> \d+\.\d+ ) \s+ update
          | (?<date>
                \d{4}[/.-]\d{1,2}[/.-]\d{1,2} (?: ,?\s+ \d{1,2}:\d{2}(?: :\d{2} )? )?
              | (?<![\d/]) \d{1,2}/\d{1,2} (?: ,\s*\d{4} )? \s+ \d{1,2}:\d{2}(?: :\d{2} )?
              | \d{1,2}:\d{2},?\s+ (?&month)\s+ \d{1,2} (?: ,\s*\d{4} )?
              | (?&month)\s+ \d{1,2} (?: ,\s*\d{4} )? (?: ,?\s+ \d{1,2}:\d{2}(?: :\d{2} )? )?
            ) (?<update> \s*\(after\s+(?: the\s+ )?update\) )?
              (?: \s*[(（] (?: utc\s*(?<offset> [+-]\s*\d{1,2} ) | (?<server> server\s+time ) ) [)）] )?
          (?(DEFINE) (?<month> \b(?: jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec )[a-z]*\.? ) )
        ~xiu
        REGEX;

    /** An update opens the game at this time for everybody: the maintenance is from 06:00 to 11:00 UTC+8 */
    private const array UPDATE_TIME = ['time' => '11:00:00', 'offset' => 8];

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * From the first date of the text to the last one.
     *
     * @param string        $notice        for the log, when a text with a time cannot be read
     * @param ?TimelineDate $fallbackStart when the text gives no start, or one that is not known ("From server launch")
     *
     * @return ?NoticePeriod null when the event has no known end, or the text cannot be read
     */
    public function parse(string $text, string $notice, GameVersions $versions = new GameVersions(), ?TimelineDate $fallbackStart = null): ?NoticePeriod
    {
        if (preg_match('/\bpermanent(ly)?\b|\blong-term\b/i', $text)) {
            return null;
        }

        try {
            $period = $this->read($text, $versions, $fallbackStart);
        } catch (\UnexpectedValueException|\InvalidArgumentException $e) {
            $this->logger->warning('Dates of a notice not read, its event is not in the timeline', ['notice' => $notice, 'text' => mb_substr($text, 0, 300), 'error' => $e->getMessage()]);

            return null;
        }

        return $period;
    }

    /**
     * The first date of a text.
     */
    public function parseDate(string $text): ?TimelineDate
    {
        $tokens = $this->tokenize($text, new GameVersions());

        return $tokens !== [] && is_array($tokens[0]) ? self::toDate($tokens[0], false) : null;
    }

    /**
     * @throws \UnexpectedValueException when the text has a time, and no period
     */
    private function read(string $text, GameVersions $versions, ?TimelineDate $fallbackStart): ?NoticePeriod
    {
        $tokens = $this->tokenize($text, $versions);
        if ($tokens === []) {
            return preg_match('/\d:\d{2}/', $text) ? throw new \UnexpectedValueException('No date.') : null;
        }

        if (count($tokens) === 1) {
            // "From server launch until 2027/01/24 03:59"
            if (!is_array($tokens[0]) || !preg_match('/(?:\buntil\b|\bto\b|[-–—~])\s*$/iu', strstr($text, $tokens[0]['text'], true) ?: '')) {
                return is_array($tokens[0]) ? throw new \UnexpectedValueException('Only one date.') : null;
            }
            array_unshift($tokens, null);
        }

        $start = array_shift($tokens);
        $start = (is_array($start) ? self::toDate($start, false) : $start) ?? $fallbackStart;
        $ends = array_map(static fn (array|TimelineDate|null $token): ?TimelineDate => is_array($token) ? self::toDate($token, true) : $token, $tokens);
        if (in_array(null, $ends, true)) {
            // The end of a version that is not known yet
            return null;
        }

        // Any server: the zones of two dates can only differ when the dates are weeks apart
        $zone = new \DateTimeZone('UTC');
        usort($ends, static fn (TimelineDate $a, TimelineDate $b): int => $a->toInstant($zone) <=> $b->toInstant($zone));
        $end = end($ends);
        if ($start === null || $start->toInstant($zone) >= $end->toInstant($zone)) {
            throw new \UnexpectedValueException($start === null ? 'No start.' : 'The end is not after the start.');
        }

        return new NoticePeriod($start, $end);
    }

    /**
     * @return list<array{text: string, year: ?int, month: int, day: int, time: ?string, offset: ?int}|TimelineDate|null> in
     *         the order of the text: a date, the limit of a version, or null for one that is not known
     */
    private function tokenize(string $text, GameVersions $versions): array
    {
        preg_match_all(self::TOKENS, $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        $tokens = [];
        $zones = [];
        foreach ($matches as $match) {
            if ($match['date'] !== null) {
                $zones[count($tokens)] = match (true) {
                    $match['update'] !== null => self::UPDATE_TIME['offset'],
                    $match['offset'] !== null => (int) str_replace(' ', '', $match['offset']),
                    $match['server'] !== null => 'server',
                    default => null,
                };
                $tokens[] = self::parseDigits($match['date'], $match['update'] !== null);
                continue;
            }
            array_push($tokens, ...match (true) {
                $match['whole'] !== null => [$versions->startOf($match['whole']), $versions->endOf($match['whole'])],
                $match['end'] !== null => [$versions->endOf($match['end'])],
                $match['end_before'] !== null => [$versions->endOf($match['end_before'])],
                $match['next'] !== null => [$versions->endBefore($match['next'])],
                default => [$versions->startOf($match['start'])],
            });
        }

        // A zone is often written once, after the last date
        $zone = null;
        foreach (array_reverse(array_keys($zones)) as $i) {
            $zone = $zones[$i] ?? $zone;
            $tokens[$i]['offset'] = is_int($zone) ? $zone : null;
        }

        return $this->addYears($tokens);
    }

    /**
     * @return array{text: string, year: ?int, month: int, day: int, time: ?string, offset: ?int}
     */
    private static function parseDigits(string $date, bool $afterUpdate): array
    {
        if (preg_match('/^(\d{4})\D(\d{1,2})\D(\d{1,2})/', $date, $match)) {
            [, $year, $month, $day] = array_map(intval(...), $match);
        } elseif (preg_match('~^(\d{1,2})/(\d{1,2})(?:,\s*(\d{4}))?~', $date, $match)) {
            [$year, $month, $day] = [isset($match[3]) ? (int) $match[3] : null, (int) $match[1], (int) $match[2]];
        } else {
            preg_match('/([a-z]{3})[a-z]*\.?\s+(\d{1,2})(?:,\s*(\d{4})\b)?/i', $date, $match);
            [$year, $month, $day] = [isset($match[3]) ? (int) $match[3] : null, (int) date('n', strtotime('1 ' . $match[1] . ' 2000')), (int) $match[2]];
        }

        $time = null;
        if ($afterUpdate) {
            $time = self::UPDATE_TIME['time'];
        } elseif (preg_match('/(\d{1,2}):(\d{2})(?::(\d{2}))?/', $date, $match)) {
            // "03:59" is the whole minute: the event closes at 04:00
            $time = sprintf('%02d:%s:%s', $match[1], $match[2], $match[3] ?? ($match[2] === '59' ? '59' : '00'));
        }

        return ['text' => $date, 'year' => $year, 'month' => $month, 'day' => $day, 'time' => $time, 'offset' => null];
    }

    /**
     * Gives a year to the dates without one: next to a date that has it, else the one that puts the last date nearest to
     * today.
     *
     * @param list<array{text: string, year: ?int, month: int, day: int, time: ?string, offset: ?int}|TimelineDate|null> $tokens
     *
     * @return list<array{text: string, year: int, month: int, day: int, time: ?string, offset: ?int}|TimelineDate|null>
     */
    private function addYears(array $tokens): array
    {
        $dates = array_keys(array_filter($tokens, is_array(...)));
        $known = array_filter($dates, static fn (int $i): bool => $tokens[$i]['year'] !== null);
        if (count($known) === count($dates)) {
            return $tokens;
        }

        $anchor = end($known);
        if ($anchor === false) {
            $anchor = end($dates);
            $now = $this->clock->now();
            $distances = [];
            foreach ([-1, 0, 1] as $years) {
                $year = (int) $now->format('Y') + $years;
                $distances[$year] = abs(gmmktime(0, 0, 0, $tokens[$anchor]['month'], $tokens[$anchor]['day'], $year) - $now->getTimestamp());
            }
            $tokens[$anchor]['year'] = array_search(min($distances), $distances, true);
        }

        $order = static fn (array $date): array => [$date['month'], $date['day'], $date['time']];
        $next = $tokens[$anchor];
        foreach (array_reverse(array_filter($dates, static fn (int $i): bool => $i < $anchor)) as $i) {
            $tokens[$i]['year'] ??= $order($tokens[$i]) > $order($next) ? $next['year'] - 1 : $next['year'];
            $next = $tokens[$i];
        }
        $previous = $tokens[$anchor];
        foreach (array_filter($dates, static fn (int $i): bool => $i > $anchor) as $i) {
            $tokens[$i]['year'] ??= $order($tokens[$i]) < $order($previous) ? $previous['year'] + 1 : $previous['year'];
            $previous = $tokens[$i];
        }

        return $tokens;
    }

    /**
     * @param array{text: string, year: int, month: int, day: int, time: ?string, offset: ?int} $date
     */
    private static function toDate(array $date, bool $isEnd): TimelineDate
    {
        return TimelineDate::fromArray([
            'at' => sprintf('%04d-%02d-%02d %s', $date['year'], $date['month'], $date['day'], $date['time'] ?? ($isEnd ? '23:59:59' : '00:00:00')),
            'offset' => $date['offset'],
        ]);
    }
}
