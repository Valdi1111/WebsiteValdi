<?php

namespace App\Tests\MangaBundle\Model;

use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PartName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PartNameTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?PartKind, ?float, 3?: string}> name, kind, number, name of the series
     */
    public static function names(): iterable
    {
        $volume = PartKind::Volume;
        $chapter = PartKind::Chapter;

        yield 'a release' => ['Arifureta - I Heart Isekai v02 (2020) (Digital) (goldenagato)', $volume, 2.0];
        yield 'v01' => ['v01', $volume, 1.0];
        yield 'v.1' => ['Title v.1', $volume, 1.0];
        yield 'vol. 1' => ['Title vol. 1', $volume, 1.0];
        yield 'Vol.03' => ['Vol.03', $volume, 3.0];
        yield 'Volume 12' => ['Title - Volume 12', $volume, 12.0];
        yield 'Volume_12' => ['Title_Volume_12', $volume, 12.0];
        yield 'several volumes' => ['Title v01-03', $volume, 1.0];

        yield 'chapter 12' => ['chapter 12', $chapter, 12.0];
        yield 'Chapter 12.5' => ['Chapter 12.5', $chapter, 12.5];
        yield 'a title after the number' => ['Chapter 12. The End of 3 Worlds', $chapter, 12.0];
        yield 'c012' => ['Title c012', $chapter, 12.0];
        yield 'Ch.012' => ['Ch.012', $chapter, 12.0];
        yield 'Chapter #7' => ['Chapter #7', $chapter, 7.0];
        yield 'Episode 100' => ['Episode 100', $chapter, 100.0];
        yield 'Ep. 3' => ['Ep. 3', $chapter, 3.0];
        yield 'Capitolo 5' => ['Capitolo 5', $chapter, 5.0];
        yield 'the second version of a chapter' => ['Chapter 012 v2', $chapter, 12.0];
        yield 'the chapter of a volume' => ['Vol.01 Ch.005', $chapter, 5.0];
        yield 'a volume with its chapters' => ['Title v01 (c001-007)', $volume, 1.0];
        yield 'several chapters' => ['Chapter 10-11', $chapter, 10.0];

        yield 'a number' => ['012', null, 12.0];
        yield 'a decimal number' => ['12.5', null, 12.5];
        yield 'a number and a title' => ['012 - 3 Days Later', null, 12.0];
        yield 'a title and a number' => ['Solo Leveling 012 [group 7]', null, 12.0];
        yield 'the number of a season' => ['S2 - 012', null, 12.0];
        yield 'a series with a number' => ['100 Girlfriends 7', null, 7.0, '100 Girlfriends'];
        yield 'zero' => ['Chapter 0', $chapter, 0.0];

        yield 'dots for spaces, a volume' => ['X.v02.2020.Digital', $volume, 2.0];
        yield 'dots for spaces, a number' => ['X.012.2020.Digital', null, 12.0];
        yield 'dots for spaces, the year first' => ['X.2020.012', null, 12.0];
        yield 'dots for spaces, only the year' => ['Oneshot.2020.Digital', null, null];

        yield 'nothing' => ['Extras', null, null];
        yield 'only the name of the series' => ['Area 88', null, null, 'Area 88'];
        yield 'a year in brackets' => ['Oneshot (2020)', null, null];
        yield 'a date' => ['Title 20201205', null, null];
        yield 'a word that ends with v or c' => ['Rev2 Doc3', null, null];
        yield 'an ordinal number' => ['The 8th Son', null, null];
    }

    #[DataProvider('names')]
    public function testRead(string $name, ?PartKind $kind, ?float $number, string $series = ''): void
    {
        $read = PartName::read($name, $series);

        $this->assertSame([$kind, $number], [$read->kind, $read->number]);
    }

    #[DataProvider('ranges')]
    public function testSeveralVolumesInOneFile(string $name, bool $several, string $series = ''): void
    {
        $this->assertSame($several, PartName::read($name, $series)->several);
    }

    public static function ranges(): iterable
    {
        yield 'v01-03' => ['Title v01-03 (2020) (Digital)', true];
        yield 'v01-v03' => ['Title v01-v03', true];
        yield 'Vol. 1 - 3' => ['Title Vol. 1 - 3', true];
        yield 'Volumes 1 – Volume 3' => ['Volume 1 – Volume 3', true];
        yield 'v01+02' => ['Title v01+02', true];
        yield 'only numbers' => ['Title 01-03', true];
        yield 'one volume' => ['Title v01 (2020) (Digital)', false];
        yield 'a volume with its chapters' => ['Title v01 (c001-007)', false];
        yield 'a title after the number' => ['012 - 3 Days Later', false];
        yield 'a number in the name of the series' => ['7-9 Title 01', false, '7-9 Title'];
        yield 'no number' => ['Extras', false];
    }
}
