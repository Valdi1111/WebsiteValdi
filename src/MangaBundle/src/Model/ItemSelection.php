<?php

namespace App\MangaBundle\Model;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;

/**
 * The series and the parts of a library that an admin chose.
 */
final readonly class ItemSelection
{
    /** In a message, before "and 12 more" */
    private const int NAMES = 5;

    /** @var list<Part> without the ones of the series chosen */
    public array $parts;

    /**
     * @param list<Series> $series
     * @param list<Part>   $parts
     */
    public function __construct(public Library $library, public array $series, array $parts)
    {
        $this->parts = array_values(array_filter($parts, static fn (Part $part): bool => !in_array($part->getSeries(), $series, true)));
    }

    /**
     * From the folder of the library.
     */
    public static function pathOf(Series|Part $item): string
    {
        return $item instanceof Series ? $item->getPath() : rtrim($item->getSeries()->getPath() . '/' . $item->getPath(), '/');
    }

    /**
     * "A", "B/Chapter 1.zip" and 12 more: for a message.
     *
     * @param non-empty-list<Series|Part> $items
     */
    public static function names(array $items): string
    {
        $names = array_map(static fn (Series|Part $item): string => '"' . self::pathOf($item) . '"', array_slice($items, 0, self::NAMES));
        $more = count($items) - count($names);

        return implode(', ', $names) . ($more > 0 ? " and $more more" : '');
    }

    /**
     * The folders of the series that have something in it.
     *
     * @return list<string>
     */
    public function folders(): array
    {
        $names = array_map(static fn (Series|Part $item): string => $item instanceof Series ? $item->getPath() : $item->getSeries()->getPath(), [...$this->series, ...$this->parts]);

        return array_values(array_unique($names));
    }
}
