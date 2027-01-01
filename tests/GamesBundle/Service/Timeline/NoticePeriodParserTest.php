<?php

namespace App\Tests\GamesBundle\Service\Timeline;

use App\GamesBundle\Entity\TimelineDate;
use App\GamesBundle\Model\Timeline\GameVersions;
use App\GamesBundle\Service\Timeline\NoticePeriodParser;
use App\GamesBundle\Service\Timeline\NoticeText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Clock\MockClock;

/**
 * The texts are copied from the notices of the games, and from their older ones.
 */
class NoticePeriodParserTest extends TestCase
{
    /** @var list<string> */
    private array $warnings = [];

    private function parser(string $now = '2027-01-01 12:00:00 UTC'): NoticePeriodParser
    {
        $logger = new class($this->warnings) extends AbstractLogger {
            /**
             * @param list<string> $warnings
             */
            public function __construct(private array &$warnings)
            {
            }

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->warnings[] = $context['error'];
            }
        };

        return new NoticePeriodParser(new MockClock($now), $logger);
    }

    private static function versions(): GameVersions
    {
        $date = static fn (string $at, ?int $offset = 8): TimelineDate => TimelineDate::fromArray(['at' => $at, 'offset' => $offset]);

        return new GameVersions([
            '7.2' => ['start' => $date('2026-11-04 11:00:00'), 'end' => $date('2026-12-16 05:59:59')],
            '7.3' => ['start' => $date('2026-12-16 11:00:00'), 'end' => $date('2027-01-27 05:59:59')],
            '9.2' => ['start' => $date('2026-12-24 11:00:00', null), 'end' => $date('2027-02-25 04:00:00', null)],
        ]);
    }

    /**
     * The instants on the European server.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function periods(): iterable
    {
        yield 'server time on both dates' => ['2026/12/31 10:00 (server time) - 2027/01/18 03:59 (server time)', '2026-12-31 10:00:00 +01:00', '2027-01-18 03:59:59 +01:00'];
        yield 'zone only after the last date' => ['2026-12-31 04:00 - 2027-01-14 03:59 (server time)', '2026-12-31 04:00:00 +01:00', '2027-01-14 03:59:59 +01:00'];
        yield 'another zone after the last date' => ['2026-10-15 10:00 - 2026-11-01 09:59 (UTC+8)', '2026-10-15 10:00:00 +08:00', '2026-11-01 09:59:59 +08:00'];
        yield 'two zones' => ['2025-05-23 00:00 (UTC+8) - 2025-06-11 03:59 (server time)', '2025-05-23 00:00:00 +08:00', '2025-06-11 03:59:59 +01:00'];
        yield 'seconds' => ['2026/12/31 04:00:00 (Server Time) – 2027/01/14 03:59:59 (Server Time)', '2026-12-31 04:00:00 +01:00', '2027-01-14 03:59:59 +01:00'];
        yield 'a day without zero' => ['2026-06-25 04:00 - 2026-7-9 03:59 (server time)', '2026-06-25 04:00:00 +01:00', '2026-07-09 03:59:59 +01:00'];
        yield 'no zone' => ['04:00, JAN 1, 2027 ~ 04:00, JAN 28, 2027', '2027-01-01 04:00:00 +01:00', '2027-01-28 04:00:00 +01:00'];
        yield 'hour first, no year' => ['18:00, OCT 22 ~ 18:00, NOV 19 (UTC+8)', '2026-10-22 18:00:00 +08:00', '2026-11-19 18:00:00 +08:00'];
        yield 'hour first, year only at the end' => ['18:00, DEC 31 ~ 18:00, JAN 28, 2026 (UTC+8)', '2025-12-31 18:00:00 +08:00', '2026-01-28 18:00:00 +08:00'];
        yield 'after update, no year' => ['Dec 23 (after update) – Feb 3, 05:59 (UTC+8)', '2026-12-23 11:00:00 +08:00', '2027-02-03 05:59:59 +08:00'];
        yield 'after update, server time' => ['Nov 11 (after update) – Dec 23, 05:59 (server time)', '2026-11-11 11:00:00 +08:00', '2026-12-23 05:59:59 +01:00'];
        yield 'a start without hour' => ['Dec 17, 2026 – Jan 24, 2027, 23:59 (UTC+8)', '2026-12-17 00:00:00 +08:00', '2027-01-24 23:59:59 +08:00'];
        yield 'an end without hour' => ['2026/12/31 11:00 - 2027/01/07 (UTC+9)', '2026-12-31 11:00:00 +09:00', '2027-01-07 23:59:59 +09:00'];
        yield 'zone in full-width parentheses' => ['2026/12/02 11:00 – 2027/01/13 05:59（UTC+8）', '2026-12-02 11:00:00 +08:00', '2027-01-13 05:59:59 +08:00'];
        yield 'month name with seconds' => ['December 16, 2026, 11:00 – January 18, 2027, 11:59:59 (UTC+8)', '2026-12-16 11:00:00 +08:00', '2027-01-18 11:59:59 +08:00'];
        yield 'month and day' => ['2026/12/15 11:00 - 12/29 04:00 (UTC+9)', '2026-12-15 11:00:00 +09:00', '2026-12-29 04:00:00 +09:00'];
        yield 'month and day, into the next year' => ['2026/12/31 11:00 - 1/7 04:00 (UTC+9)', '2026-12-31 11:00:00 +09:00', '2027-01-07 04:00:00 +09:00'];
        yield 'start of a version' => ['After the Version 7.3 update – 2027/01/25 03:59 (server time)', '2026-12-16 11:00:00 +08:00', '2027-01-25 03:59:59 +01:00'];
        yield 'start of a version, without "after"' => ['Version 7.3 Update - 2027-02-01 23:59 (UTC+8)', '2026-12-16 11:00:00 +08:00', '2027-02-01 23:59:59 +08:00'];
        yield 'a whole version' => ['Available throughout the entirety of Version 7.3', '2026-12-16 11:00:00 +08:00', '2027-01-27 05:59:59 +08:00'];
        yield 'end of a version' => ['After the v9.2 update ~ the end of v9.2', '2026-12-24 11:00:00 +01:00', '2027-02-25 04:00:00 +01:00'];
        yield 'before the next version' => ['After the v9.2 update ~ before the v9.3 update', '2026-12-24 11:00:00 +01:00', '2027-02-25 04:00:00 +01:00'];
        yield 'before a version ends' => ['10:00, DEC 31, 2026 ~ before v9.2 ends', '2026-12-31 10:00:00 +01:00', '2027-02-25 04:00:00 +01:00'];
        yield 'phases in lines' => ["Phase I\n2026/12/31 10:00 (server time)\n2027/01/18 03:59 (server time)\nPhase II\n2027/01/02 04:00 (server time)", '2026-12-31 10:00:00 +01:00', '2027-01-18 03:59:59 +01:00'];
    }

    #[DataProvider('periods')]
    public function testPeriod(string $text, string $start, string $end): void
    {
        $period = $this->parser()->parse($text, 'Notice', self::versions());

        $server = new \DateTimeZone('+01:00');
        $this->assertNotNull($period, $this->warnings[0] ?? '');
        $this->assertSame([$start, $end], [$period->start->toInstant($server)->format('Y-m-d H:i:s P'), $period->end->toInstant($server)->format('Y-m-d H:i:s P')]);
        $this->assertSame([], $this->warnings);
    }

    /**
     * What the games write on purpose: nobody has to look at it.
     */
    #[TestWith(['Permanently available after 2027-01-14 10:00 (server time)'])]
    #[TestWith(['After the Version 7.2 update and until the end of the Version 7.x'])]
    #[TestWith(['After Version 4.0 Update.'])]
    #[TestWith(['Each Challenge Cycle spans across multiple Challenge Phases, which reset with version updates.'])]
    public function testAnEventWithoutAKnownEndIsLeftOut(string $text): void
    {
        $this->assertNull($this->parser()->parse($text, 'Notice', self::versions()));
        $this->assertSame([], $this->warnings);
    }

    #[TestWith(['From 2026-03-26 04:00 (server time)', 'Only one date.'])]
    #[TestWith(['2027/01/18 03:59 - 2026/12/31 10:00', 'The end is not after the start.'])]
    #[TestWith(['From the Version 1.0 update until 2027/02/17 03:59:59 (server time).', 'No start.'])]
    #[TestWith(['1er janvier à 04:00', 'No date.'])]
    #[TestWith(['2027/01/32 04:00 - 2027/02/32 04:00', 'Invalid wall-clock time "2027-01-32 04:00:00".'])]
    public function testATextWithATimeThatCannotBeReadIsReported(string $text, string $error): void
    {
        $this->assertNull($this->parser()->parse($text, 'Notice'));
        $this->assertSame([$error], $this->warnings);
    }

    #[TestWith(['From server launch until 2027/01/24 03:59:59 (server time).'])]
    #[TestWith(['From the Version 1.0 update until 2027/01/24 03:59:59 (server time).'])]
    public function testTheStartCanComeFromTheNotice(string $text): void
    {
        $shownAt = TimelineDate::fromTimestamp(strtotime('2026-12-14 03:00:00 UTC'));

        $period = $this->parser()->parse($text, 'Notice', fallbackStart: $shownAt);

        $this->assertSame($shownAt, $period?->start);
        $this->assertSame('2027-01-24 03:59:59', $period->end->toInstant(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
    }

    public function testTheYearIsTheNearestOne(): void
    {
        $years = fn (string $now): string => $this->parser($now)->parse('Dec 23 (after update) – Jan 13, 05:59 (UTC+8)', 'Notice')->end->toInstant(new \DateTimeZone('UTC'))->format('Y');

        $this->assertSame(['2027', '2027', '2026'], [$years('2026-12-20 UTC'), $years('2027-03-01 UTC'), $years('2026-02-01 UTC')]);
    }

    public function testKeyOfAnEventThatComesBack(): void
    {
        $key = fn (string $text): string => $this->parser()->parse($text, 'Notice')->keyOf('Gold Clash');

        $this->assertSame('gold clash|2026-10-26', $key('Oct 26, 05:00 – Nov 9, 04:59 (server time)'));
        $this->assertSame('gold clash|2026-11-23', $key('Nov 23, 05:00 – Dec 7, 04:59 (server time)'));
    }

    public function testTextOfANotice(): void
    {
        $lines = NoticeText::lines('<p>〓Event Duration〓</p><p>After the <b>Version 7.3</b> update&nbsp;&lt;br&gt;– 2027/01/25</p><Title2>◇ Rate-Up Characters</><Text>a &amp;amp; b</>' . "\r\n\r\n<p> </p>");

        $this->assertSame(['〓Event Duration〓', 'After the Version 7.3 update', '– 2027/01/25', '◇ Rate-Up Charactersa & b'], $lines);
    }

    public function testSentencesOfANotice(): void
    {
        $lines = ['Dear Travelers,', 'Event Overview', '● Log in for 7 days!', 'Watch the live streams. https://example.com/x', '>> Click to Take Part <<', '✦Duration✦', 'Not this one.'];

        $this->assertSame('Log in for 7 days! Watch the live streams.', NoticeText::before($lines, 'Duration'));
        $this->assertNull(NoticeText::before(['Dear Detective,', '◇ Event Duration'], 'Event Duration'));
    }

    /**
     * @param list<string> $lines
     */
    #[TestWith([['✦Duration✦', 'A'], 'A'])]
    #[TestWith([['✦Duration: A'], 'A'])]
    #[TestWith([['✦Duration✦ A'], 'A'])]
    #[TestWith([['● Duration', 'A', 'B'], 'A'])]
    #[TestWith([['During the event', 'Duration of the effect', 'x'], null])]
    #[TestWith([['Duration'], null])]
    public function testTextAfterAHeading(array $lines, ?string $expected): void
    {
        $this->assertSame($expected, NoticeText::after($lines, 'Duration'));
    }
}
