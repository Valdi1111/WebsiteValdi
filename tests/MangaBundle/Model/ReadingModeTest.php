<?php

namespace App\Tests\MangaBundle\Model;

use App\MangaBundle\Model\ReadingMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReadingModeTest extends TestCase
{
    /**
     * @return iterable<string, array{0: ReadingMode, 1: list<array{?int, ?int}>, 2?: string}> mode, sizes of the pages, type of the series
     */
    public static function pages(): iterable
    {
        yield 'a manga' => [ReadingMode::RightToLeft, [[1000, 1500], [2000, 1500], [1000, 1500]]];
        yield 'strips, with a cover' => [ReadingMode::Vertical, [[800, 1200], [720, 2400], [720, 15000]]];
        yield 'a manga with one strip' => [ReadingMode::RightToLeft, [[1000, 1500], [1000, 1500], [1000, 4000]]];
        yield 'sizes not known yet' => [ReadingMode::Vertical, [[720, 2400], [null, null], [null, null]]];
        yield 'no size' => [ReadingMode::RightToLeft, [[null, null]]];
        yield 'no page' => [ReadingMode::RightToLeft, []];
        yield 'a manhwa in pages' => [ReadingMode::LeftToRight, [[1000, 1500], [2000, 1500]], 'manhwa'];
        yield 'a manhwa in strips' => [ReadingMode::Vertical, [[800, 1200], [720, 2400]], 'manhwa'];
        yield 'a manhua: both directions exist' => [ReadingMode::RightToLeft, [[1000, 1500]], 'manhua'];
    }

    /**
     * @param list<array{?int, ?int}> $pages
     */
    #[DataProvider('pages')]
    public function testTheAutomaticMode(ReadingMode $mode, array $pages, ?string $type = null): void
    {
        $this->assertSame($mode, ReadingMode::fromPages(array_map(static fn (array $size): array => ['width' => $size[0], 'height' => $size[1]], $pages), $type));
    }
}
