<?php

namespace App\Tests\MangaBundle\Model;

use App\MangaBundle\Model\ReadingDirection;
use App\MangaBundle\Model\ReadingMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReadingModeTest extends TestCase
{
    /**
     * @return iterable<string, array{ReadingMode, list<array{?int, ?int}>}> mode, sizes of the pages
     */
    public static function pages(): iterable
    {
        yield 'a manga' => [ReadingMode::Pages, [[1000, 1500], [2000, 1500], [1000, 1500]]];
        yield 'strips, with a cover' => [ReadingMode::Strip, [[800, 1200], [720, 2400], [720, 15000]]];
        yield 'a manga with one strip' => [ReadingMode::Pages, [[1000, 1500], [1000, 1500], [1000, 4000]]];
        yield 'sizes not known yet' => [ReadingMode::Strip, [[720, 2400], [null, null], [null, null]]];
        yield 'no size' => [ReadingMode::Pages, [[null, null]]];
        yield 'no page' => [ReadingMode::Pages, []];
    }

    /**
     * @param list<array{?int, ?int}> $pages
     */
    #[DataProvider('pages')]
    public function testTheAutomaticMode(ReadingMode $mode, array $pages): void
    {
        $this->assertSame($mode, ReadingMode::fromPages(array_map(static fn (array $size): array => ['width' => $size[0], 'height' => $size[1]], $pages)));
    }

    /**
     * @return iterable<string, array{ReadingDirection, ReadingMode, ?string}> direction, mode, type of the series
     */
    public static function series(): iterable
    {
        yield 'a manga' => [ReadingDirection::RightToLeft, ReadingMode::Pages, 'manga'];
        yield 'not matched' => [ReadingDirection::RightToLeft, ReadingMode::Pages, null];
        yield 'a manhwa in pages' => [ReadingDirection::LeftToRight, ReadingMode::Pages, 'manhwa'];
        yield 'a manhua: both directions exist' => [ReadingDirection::RightToLeft, ReadingMode::Pages, 'manhua'];
        yield 'a strip' => [ReadingDirection::LeftToRight, ReadingMode::Strip, null];
    }

    #[DataProvider('series')]
    public function testTheAutomaticDirection(ReadingDirection $direction, ReadingMode $mode, ?string $type): void
    {
        $this->assertSame($direction, ReadingDirection::fromSeries($mode, $type));
    }
}
