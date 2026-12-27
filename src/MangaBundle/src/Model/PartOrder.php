<?php

namespace App\MangaBundle\Model;

use App\MangaBundle\Entity\Part;

/**
 * Gives the parts of a series their place (Part::$position).
 *
 * The automatic order is: the volumes, then the chapters, each by number, then the ones without a number, by name. When
 * the numbers start again in each folder ("Season 1/Chapter 1", "Season 2/Chapter 1"), a folder comes after the other.
 * When they start again in the same folder with each season ("S1 Ep. 1", "S2 Ep. 1"), a season comes after the other,
 * and what has no season is before the first one.
 * A part with a place chosen by an admin takes it, and the others follow around it.
 */
final class PartOrder
{
    /**
     * @param array<Part> $parts the parts of one series, without the missing ones
     *
     * @return list<Part> in their order
     */
    public static function apply(array $parts): array
    {
        $folders = $seasons = [];
        foreach ($parts as $part) {
            if ($part->getNumber() !== null) {
                $number = $part->getKind()->value . $part->getNumber();
                $folders[$number][$part->getFolder()] = true;
                $seasons[$part->getFolder() . '/' . $number][PartName::season($part->getName()) ?? 0] = true;
            }
        }
        $startAgain = static fn (array $places): bool => count($places) > 1;
        $byFolder = array_any($folders, $startAgain);
        $bySeason = array_any($seasons, $startAgain);
        $key = static fn (Part $part): array => [
            $byFolder ? NaturalOrder::key($part->getFolder()) : '',
            $bySeason ? PartName::season($part->getName()) ?? ($part->getNumber() === null ? INF : 0) : 0,
            $part->getKind() === PartKind::Chapter,
            $part->getNumber() ?? INF,
        ];

        $ordered = NaturalOrder::sort($parts, static fn (Part $part): string => $part->getPath());
        // Stable: equal parts stay by name
        usort($ordered, static fn (Part $a, Part $b): int => $key($a) <=> $key($b));

        $fixed = array_filter($ordered, static fn (Part $part): bool => $part->getFixedPosition() !== null);
        usort($fixed, static fn (Part $a, Part $b): int => $a->getFixedPosition() <=> $b->getFixedPosition());
        $ordered = array_values(array_filter($ordered, static fn (Part $part): bool => $part->getFixedPosition() === null));
        foreach ($fixed as $part) {
            array_splice($ordered, $part->getFixedPosition() - 1, 0, [$part]);
        }

        foreach ($ordered as $index => $part) {
            $part->setPosition($index + 1);
        }

        return $ordered;
    }
}
