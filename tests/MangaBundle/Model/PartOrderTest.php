<?php

namespace App\Tests\MangaBundle\Model;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PartName;
use App\MangaBundle\Model\PartOrder;
use App\MangaBundle\Model\PartType;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PartOrderTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>}> paths in their order
     */
    public static function paths(): iterable
    {
        yield 'by number, whatever the rest of the name' => [['Zeta Chapter 1', 'Beta Chapter 2', 'Alfa Chapter 10', 'Extras', 'Omake']];
        yield 'the volumes first' => [['Volume 1', 'Volume 2', 'Chapter 10', 'Chapter 11']];
        yield 'numbers that go on in the next folder' => [['A/Chapter 1', 'A/Chapter 2', 'Chapter 3', 'B/Chapter 4']];
        yield 'numbers that start again in each folder' => [['Season 1/Chapter 1', 'Season 1/Chapter 2', 'Season 2/Chapter 1', 'Season 10/Chapter 1']];
        yield 'seasons in the names' => [['S1 Ep. 1', 'S1 Ep. 2', 'S1 Ep. 10', 'S2 Ep. 1', 'S2 Ep. 2', 'S10 Ep. 1']];
        yield 'a first season without its number' => [['Ep. 1', 'Ep. 2', '[Season 2] Ep. 1', '[Season 2] Ep. 2', 'Extras']];
        yield 'numbers that go on in the next season' => [['[S1] Ep. 1', 'Ep. 2', '[S2] Ep. 3', 'Ep. 4']];
        yield 'seasons in the names, in folders' => [['A/S1 Ep. 1', 'A/S2 Ep. 1', 'B/S1 Ep. 1', 'B/S2 Ep. 1']];
        yield 'the same number twice' => [['Chapter 1', 'Chapter 2', 'Chapter 2 v2', 'Chapter 3']];
    }

    /**
     * @param list<string> $paths
     */
    #[DataProvider('paths')]
    public function testAutomaticOrder(array $paths): void
    {
        $this->assertSame($paths, self::pathsOf(PartOrder::apply(array_reverse(self::parts($paths)))));
    }

    public function testAFixedPlace(): void
    {
        $parts = self::parts(['Chapter 1', 'Chapter 2', 'Chapter 3', 'Extras', 'Omake', 'Cover']);
        $parts[3]->setFixedPosition(2);
        $parts[5]->setFixedPosition(1);
        $parts[4]->setFixedPosition(99);

        $ordered = PartOrder::apply($parts);

        $this->assertSame(['Cover', 'Extras', 'Chapter 1', 'Chapter 2', 'Chapter 3', 'Omake'], self::pathsOf($ordered));
        $this->assertSame([1, 2, 3, 4, 5, 6], array_map(static fn (Part $part): int => $part->getPosition(), $ordered));
    }

    public function testTheMissingPartsAreLast(): void
    {
        $parts = self::parts(['Chapter 1', 'Chapter 2', 'Chapter 3', 'Chapter 4', 'Chapter 5']);
        $parts[1]->setState(DiskState::Missing);
        $parts[0]->setState(DiskState::Missing)->setFixedPosition(1);
        $parts[2]->setState(DiskState::Ignored);
        $parts[4]->setFixedPosition(1);

        $ordered = PartOrder::apply($parts);

        $this->assertSame(['Chapter 5', 'Chapter 4', 'Chapter 1', 'Chapter 2'], self::pathsOf($ordered), 'In the automatic order, without the ignored ones');
        $this->assertSame([1, 2, 3, 4], array_map(static fn (Part $part): int => $part->getPosition(), $ordered));
    }

    public function testTheMissingPartsAreShownWhereTheyWere(): void
    {
        $parts = self::parts(['Chapter 1', 'Chapter 2', 'Chapter 3', 'Chapter 4', 'Chapter 5']);
        foreach ($parts as $id => $part) {
            new \ReflectionProperty($part, 'id')->setValue($part, $id + 1);
        }
        foreach ([0, 2, 3] as $index) {
            $parts[$index]->setState(DiskState::Missing);
        }
        $this->assertSame(['Chapter 1', 'Chapter 2', 'Chapter 3', 'Chapter 4', 'Chapter 5'], self::pathsOf(PartOrder::withMissingInPlace(PartOrder::apply($parts))));

        $parts[4]->setFixedPosition(1);
        $this->assertSame(['Chapter 1', 'Chapter 5', 'Chapter 2', 'Chapter 3', 'Chapter 4'], self::pathsOf(PartOrder::withMissingInPlace(PartOrder::apply($parts))), 'After the part that was before them');
    }

    /**
     * @param list<string> $paths
     *
     * @return list<Part>
     */
    private static function parts(array $paths): array
    {
        $series = new Series(MangaFixture::library(), 'Title');

        return array_map(static function (string $path) use ($series): Part {
            $name = PartName::read(basename($path));

            return new Part($series, $path, PartType::Folder)->setKind($name->kind ?? PartKind::Chapter)->setNumber($name->number);
        }, $paths);
    }

    /**
     * @param list<Part> $parts
     *
     * @return list<string>
     */
    private static function pathsOf(array $parts): array
    {
        return array_map(static fn (Part $part): string => $part->getPath(), $parts);
    }
}
