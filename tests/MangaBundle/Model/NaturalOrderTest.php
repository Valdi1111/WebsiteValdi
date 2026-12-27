<?php

namespace App\Tests\MangaBundle\Model;

use App\MangaBundle\Model\NaturalOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NaturalOrderTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>}> names in their order
     */
    public static function names(): iterable
    {
        yield 'numbers' => [['Chapter 1', 'Chapter 2', 'Chapter 10', 'Chapter 100']];
        yield 'zeros of different lengths' => [['p1.jpg', 'p02.jpg', 'p3.jpg', 'p010.jpg']];
        yield 'several numbers' => [['v1 c9', 'v1 c10', 'v2 c1', 'v10 c1']];
        yield 'letter case' => [['a', 'B', 'c']];
        yield 'folders' => [['ch1/2.jpg', 'ch1/10.jpg', 'ch1 bis/1.jpg', 'ch2/1.jpg']];
        yield 'long numbers' => [['1', '99999999999999999998', '99999999999999999999', '100000000000000000000']];
    }

    /**
     * @param list<string> $names
     */
    #[DataProvider('names')]
    public function testSort(array $names): void
    {
        $this->assertSame($names, NaturalOrder::sort(array_reverse($names), static fn (string $name): string => $name));
    }
}
