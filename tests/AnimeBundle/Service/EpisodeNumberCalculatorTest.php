<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Exception\InvalidEpisodeNumberException;
use App\AnimeBundle\Model\EpisodeNumberingWarning;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class EpisodeNumberCalculatorTest extends TestCase
{
    private EpisodeNumberCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new EpisodeNumberCalculator();
    }

    /**
     * @return iterable<string, array{0: string, 1: ?string, 2: int, 3: string, 4: ?string, 5: list<int|float>, 6: list<EpisodeNumberingWarning>}>
     */
    public static function computeProvider(): iterable
    {
        // [provider episode number, provider file, offset, expected episode, expected file, expected numbers, expected warnings]

        // C1: the season digit in the title is never touched, only the number after the marker
        yield 'season digit kept (C1)' => ['3', 'KusuriyaNoHitorigoto3_Ep_03_SUB_ITA.mp4', 12, '15', 'KusuriyaNoHitorigoto3_Ep_15_SUB_ITA.mp4', [15], []];
        // C2: zero padding survives a negative offset
        yield 'padding kept with a negative offset (C2)' => ['13', 'Show_Ep_13_SUB_ITA.mp4', -12, '1', 'Show_Ep_01_SUB_ITA.mp4', [1], []];
        // C3: padded ranges are renamed too
        yield 'padded range renamed (C3)' => ['7-8', 'Show_Ep_07-08_SUB_ITA.mp4', 12, '19-20', 'Show_Ep_19-20_SUB_ITA.mp4', [19, 20], []];
        // C4: the provider episode number wins over the number in the file name (D2)
        yield 'provider episode number wins (C4)' => ['13', 'KusuriyanoHitorigoto3_Ep_49_SUB_ITA.mp4', 12, '25', 'KusuriyanoHitorigoto3_Ep_25_SUB_ITA.mp4', [25], [EpisodeNumberingWarning::fileNumberMismatch]];
        // C5: OVA, Special and Movie are offset like episodes (D17)
        yield 'OVA offset (C5)' => ['1', 'BurnTheWitch_OVA_01_SUB_ITA.mp4', 2, '3', 'BurnTheWitch_OVA_03_SUB_ITA.mp4', [3], []];
        yield 'Special offset (C5)' => ['1', 'Iseleve_Special_01_SUB_ITA.mp4', 1, '2', 'Iseleve_Special_02_SUB_ITA.mp4', [2], []];
        yield 'numbered Movie offset (C5)' => ['1', 'Show_Movie_01_SUB_ITA.mp4', 1, '2', 'Show_Movie_02_SUB_ITA.mp4', [2], []];
        yield 'Movie without number kept (C5)' => ['1', 'Show_Movie_SUB_ITA.mp4', 1, '2', 'Show_Movie_SUB_ITA.mp4', [2], [EpisodeNumberingWarning::missingMarker]];
        // C6: ranges are written first-last, while the numbers list stays expanded
        yield 'range first-last (C6)' => ['7-9', null, 0, '7-9', null, [7, 8, 9], []];
        yield 'range first-last with offset (C6)' => ['7-9', 'Show_Ep_07-09_SUB_ITA.mp4', 12, '19-21', 'Show_Ep_19-21_SUB_ITA.mp4', [19, 20, 21], []];
        // C7 and D15: offset 0 keeps the provider file name byte for byte
        yield 'offset 0 keeps the name (C7)' => ['07', 'X_Ep_07_SUB_ITA.mp4', 0, '7', 'X_Ep_07_SUB_ITA.mp4', [7], []];
        yield 'offset 0 keeps a mismatching name' => ['5', 'MahoutsukaiNoYome2_Ep_17_SUB_ITA.mp4', 0, '5', 'MahoutsukaiNoYome2_Ep_17_SUB_ITA.mp4', [5], []];

        // Decimals
        yield 'decimal episode' => ['14.5', 'KusuriyaNoHitorigoto3_Ep_14.5_SUB_ITA.mp4', 12, '26.5', 'KusuriyaNoHitorigoto3_Ep_26.5_SUB_ITA.mp4', [26.5], []];
        yield 'padded decimal episode' => ['7.5', 'Show_Ep_07.5_SUB_ITA.mp4', 1, '8.5', 'Show_Ep_08.5_SUB_ITA.mp4', [8.5], []];
        // Padding only ever grows the width, it never truncates
        yield 'number wider than the padding' => ['99', 'Show_Ep_99_SUB_ITA.mp4', 1, '100', 'Show_Ep_100_SUB_ITA.mp4', [100], []];
        yield 'three-digit padding' => ['5', 'OnePiece_Ep_005_SUB_ITA.mp4', 1000, '1005', 'OnePiece_Ep_1005_SUB_ITA.mp4', [1005], []];
        // Marker variants and separators
        yield 'Episode marker' => ['3', 'Show - Episode 03 [1080p].mkv', 12, '15', 'Show - Episode 15 [1080p].mkv', [15], []];
        yield 'Episodio marker' => ['3', 'Show.Episodio.03.mkv', 12, '15', 'Show.Episodio.15.mkv', [15], []];
        yield 'EP marker without separator' => ['3', 'Show_EP03_SUB_ITA.mp4', 12, '15', 'Show_EP15_SUB_ITA.mp4', [15], []];
        yield 'last marker wins' => ['5', 'Episode_of_Show_Ep_05_SUB_ITA.mp4', 1, '6', 'Episode_of_Show_Ep_06_SUB_ITA.mp4', [6], []];
        yield 'marker word inside a title is ignored' => ['5', 'Step_05_Show_Ep_05_SUB_ITA.mp4', 1, '6', 'Step_05_Show_Ep_06_SUB_ITA.mp4', [6], []];
        yield 'no marker keeps the name' => ['5', 'Show_05_SUB_ITA.mp4', 1, '6', 'Show_05_SUB_ITA.mp4', [6], [EpisodeNumberingWarning::missingMarker]];
        yield 'number at the end of the name' => ['5', 'Show_Ep_05.mp4', 1, '6', 'Show_Ep_06.mp4', [6], []];
        // A range page with a single-number file gets a range token, and vice versa
        yield 'range page on a single-number file' => ['7-8', 'Show_Ep_07_SUB_ITA.mp4', 1, '8-9', 'Show_Ep_08-09_SUB_ITA.mp4', [8, 9], [EpisodeNumberingWarning::fileNumberMismatch]];
        // Episode 0 is valid
        yield 'episode zero' => ['13', 'Show_Ep_13_SUB_ITA.mp4', -13, '0', 'Show_Ep_00_SUB_ITA.mp4', [0], []];
        // Unparsable provider episode numbers keep the provider values
        yield 'text provider episode number with offset' => ['OVA', 'Show_OVA_SUB_ITA.mp4', 3, 'OVA', 'Show_OVA_SUB_ITA.mp4', [], [EpisodeNumberingWarning::unparsedEpisode]];
        yield 'text provider episode number without offset' => ['OVA', 'Show_OVA_SUB_ITA.mp4', 0, 'OVA', 'Show_OVA_SUB_ITA.mp4', [], []];
        yield 'missing file name' => ['3', null, 12, '15', null, [15], []];
    }

    /**
     * @param list<int|float> $numbers
     * @param list<EpisodeNumberingWarning> $warnings
     */
    #[DataProvider('computeProvider')]
    public function testCompute(string $page, ?string $file, int $offset, string $episode, ?string $expectedFile, array $numbers, array $warnings): void
    {
        $numbering = $this->calculator->compute($page, $file, $offset);

        self::assertSame($episode, $numbering->getEpisode());
        self::assertSame($expectedFile, $numbering->getFile());
        self::assertSame($numbers, $numbering->getNumbers());
        self::assertSame($warnings, $numbering->getWarnings());
    }

    public function testNegativeEpisodeIsAnError(): void
    {
        $this->expectException(InvalidEpisodeNumberException::class);
        $this->expectExceptionMessage('Episode "5" with offset -12 would have a negative number.');

        $this->calculator->compute('5', 'Show_Ep_05_SUB_ITA.mp4', -12);
    }

    /**
     * Renumbering is always computed from the originals: going back to offset 0 restores the provider name.
     */
    public function testOffsetChangesAreComputedFromTheOriginals(): void
    {
        $original = 'KusuriyaNoHitorigoto3_Ep_03_SUB_ITA.mp4';

        self::assertSame('KusuriyaNoHitorigoto3_Ep_15_SUB_ITA.mp4', $this->calculator->compute('3', $original, 12)->getFile());
        self::assertSame('KusuriyaNoHitorigoto3_Ep_27_SUB_ITA.mp4', $this->calculator->compute('3', $original, 24)->getFile());
        self::assertSame($original, $this->calculator->compute('3', $original, 0)->getFile());
    }

    /**
     * @return iterable<string, array{0: ?string, 1: list<int|float>}>
     */
    public static function parseProvider(): iterable
    {
        yield 'integer' => ['7', [7]];
        yield 'padded integer' => ['07', [7]];
        yield 'decimal' => ['7.5', [7.5]];
        yield 'whole decimal' => ['7.0', [7]];
        yield 'integer range' => ['7-9', [7, 8, 9]];
        yield 'underscore range' => ['7_8', [7, 8]];
        yield 'spaced range' => [' 7 - 8 ', [7, 8]];
        yield 'decimal range' => ['7.5-8', [7.5, 8]];
        yield 'descending range' => ['9-7', []];
        yield 'text' => ['OVA', []];
        yield 'mixed text' => ['12v2', []];
        yield 'empty' => ['', []];
        yield 'null' => [null, []];
    }

    /**
     * @param list<int|float> $expected
     */
    #[DataProvider('parseProvider')]
    public function testParseEpisodes(?string $raw, array $expected): void
    {
        self::assertSame($expected, $this->calculator->parseEpisodes($raw));
    }

    /**
     * @return iterable<string, array{0: ?string, 1: list<int|float>}>
     */
    public static function plausibleProvider(): iterable
    {
        yield 'integer' => ['07', [7]];
        yield 'range' => ['7-9', [7, 8, 9]];
        yield 'decimal range' => ['7.5-8', [7.5, 8]];
        yield 'longest range' => ['1-100', range(1, 100)];
        yield 'too many episodes' => ['1-101', [1]];
        yield 'resolution' => ['05-1080', [5]];
        yield 'date' => ['01-20241231', [1]];
        yield 'end too big for range()' => ['01-9999999999', [1]];
        yield 'above the limit, close to its start' => ['10000-10001', [10000]];
        yield 'descending range' => ['9-7', []];
        yield 'text' => ['OVA', []];
        yield 'null' => [null, []];
    }

    /**
     * @param list<int|float> $expected
     */
    #[DataProvider('plausibleProvider')]
    public function testARangeIsOnlyBelievedWhenPlausible(?string $raw, array $expected): void
    {
        self::assertSame($expected, $this->calculator->parsePlausibleEpisodes($raw));
    }

    public function testParseFileNameSplitsTheLastToken(): void
    {
        $calculator = new EpisodeNumberCalculator();

        $parsed = $calculator->parseFileName('KusuriyaNoHitorigoto3_Ep_13_SUB_ITA.mp4');
        self::assertSame(['KusuriyaNoHitorigoto3_', 'Ep', '_', '13', '_SUB_ITA.mp4'], [$parsed->head, $parsed->marker, $parsed->separator, $parsed->number, $parsed->tail]);
        // Two names with the same scheme differ only in the number, byte for byte
        self::assertSame($parsed->scheme(), $calculator->parseFileName('KusuriyaNoHitorigoto3_Ep_01_SUB_ITA.mp4')->scheme());
        self::assertNotSame($parsed->scheme(), $calculator->parseFileName('kusuriyanohitorigoto3_ep_01_sub_ita.mp4')->scheme());
        self::assertSame('07-08', $calculator->parseFileName('Show_Ep_07-08_SUB_ITA.mp4')->number);
        self::assertNull($calculator->parseFileName('Show_Movie_SUB_ITA.mp4'));
        self::assertNull($calculator->parseFileName(null));
    }

    /**
     * A file without record is numbered from its own name.
     */
    #[TestWith(['By hand - Episode 1.mkv', 24, '25', 'By hand - Episode 25.mkv'])]
    #[TestWith(['Show_Ep_07-08_SUB_ITA.mp4', 12, '19-20', 'Show_Ep_19-20_SUB_ITA.mp4'])]
    #[TestWith(['Show_Ep_14.5.mp4', -12, '2.5', 'Show_Ep_02.5.mp4'])]
    #[TestWith(['Show_Ep_05-1080p.mp4', 12, '17', 'Show_Ep_17-1080p.mp4'])]
    #[TestWith(['Show_Ep_01-20241231.mp4', 1, '2', 'Show_Ep_02-20241231.mp4'])]
    #[TestWith(['Show_Ep_03.mp4', 0, '3', 'Show_Ep_03.mp4'])]
    public function testAFileWithoutRecordIsNumberedFromItsName(string $file, int $shift, string $episode, string $expected): void
    {
        $numbering = $this->calculator->shiftFileName($file, $shift);

        self::assertSame([$episode, $expected], [$numbering?->getEpisode(), $numbering?->getFile()]);
    }

    public function testAFileWithoutRecordNeedsANumberThatStaysPositive(): void
    {
        self::assertNull($this->calculator->shiftFileName('Trailer.mp4', 12));

        $this->expectException(InvalidEpisodeNumberException::class);
        $this->calculator->shiftFileName('Show_Ep_03.mp4', -4);
    }

    /**
     * The name of a part of a film in parts, as Plex joins them (the format the user already used for Psycho-Pass 3).
     */
    public function testPartFileNamesLoseTheEpisodeTokenAndEndWithThePart(): void
    {
        self::assertSame('Psycho-Pass3FirstInspector_SUB_ITA_part2.mp4', $this->calculator->partFileName('Psycho-Pass3FirstInspector_Ep_02_SUB_ITA.mp4', 2));
        self::assertSame('Name_SUB_ITA_part1.mp4', $this->calculator->partFileName('Name_Movie_01_SUB_ITA.mp4', 1));
        self::assertSame('Name_part3.mp4', $this->calculator->partFileName('Name_Ep_07.mp4', 3), 'no separator left before the part');
        self::assertSame('SUB_ITA_part1.mp4', $this->calculator->partFileName('Ep_01_SUB_ITA.mp4', 1));
        self::assertSame('Name_SUB_ITA_part1.mp4', $this->calculator->partFileName('Name_SUB_ITA.mp4', 1), 'a name without marker only gets the part');
        self::assertSame('Name FHD_part2.mkv', $this->calculator->partFileName('Name Ep 3 - FHD.mkv', 2));
        self::assertNull($this->calculator->partFileName(null, 1));
    }

    public function testPartsAreNumberedByProviderEpisode(): void
    {
        self::assertSame([11 => 1, 10 => 2, 12 => 3], $this->calculator->partNumbers([10 => '2', 11 => '1', 12 => '3']));
        self::assertSame([], $this->calculator->partNumbers([]));
        self::assertNull($this->calculator->partNumbers([1 => '1', 2 => 'Special']), 'parts that are not numbers cannot be ordered');

        // The episode stays the provider's, whatever the offset; the name is the part's
        $numbering = $this->calculator->compute('2', 'Name_Ep_02_SUB_ITA.mp4', 5, 2);
        self::assertSame(['2', [2], 'Name_SUB_ITA_part2.mp4'], [$numbering->getEpisode(), $numbering->getNumbers(), $numbering->getFile()]);
    }

    public function testFormatEpisodeString(): void
    {
        self::assertSame('', $this->calculator->formatEpisodeString([]));
        self::assertSame('7', $this->calculator->formatEpisodeString([7]));
        self::assertSame('7.5', $this->calculator->formatEpisodeString([7.5]));
        self::assertSame('7-9', $this->calculator->formatEpisodeString([7, 8, 9]));
    }
}
