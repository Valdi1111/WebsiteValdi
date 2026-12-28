<?php

namespace App\MangaBundle\Model;

use App\MangaBundle\Entity\Part;

/**
 * Finds the parts of a series in another folder of the same series, which was renamed or moved: by the path, then by the
 * path without the extension, then by the kind and the number, when only one part of each side has them.
 *
 * @phpstan-type Key array{id: int, path: string, type: PartType, kind: PartKind, number: ?float}
 */
final class PartMatcher
{
    /**
     * @param list<Key> $old
     * @param list<Key> $new
     *
     * @return array<int, int> the id of the new part by the id of the old one
     */
    public static function match(array $old, array $new): array
    {
        $matches = $taken = [];
        foreach ([
            static fn (array $part): string => $part['path'],
            static fn (array $part): string => $part['type']->stem($part['path']),
            static fn (array $part): ?string => $part['number'] === null ? null : $part['kind']->value . $part['number'],
        ] as $key) {
            // Among all of them, not among the ones that are left: "Chapter 1" of two seasons are not the same one
            $ofOld = self::unique($old, $key);
            foreach (self::unique($new, $key) as $value => $id) {
                if (isset($ofOld[$value]) && !isset($matches[$ofOld[$value]]) && !isset($taken[$id])) {
                    $matches[$ofOld[$value]] = $id;
                    $taken[$id] = true;
                }
            }
        }

        return $matches;
    }

    /**
     * @return Key
     */
    public static function key(Part $part): array
    {
        return ['id' => (int) $part->getId(), 'path' => $part->getPath(), 'type' => $part->getType(), 'kind' => $part->getKind(), 'number' => $part->getNumber()];
    }

    /**
     * @param list<Key>              $parts
     * @param callable(Key): ?string $key
     *
     * @return array<string, int> the id by the key, for the keys that one part has
     */
    private static function unique(array $parts, callable $key): array
    {
        $ids = [];
        foreach ($parts as $part) {
            $value = $key($part);
            if ($value !== null) {
                // With a letter in front: PHP turns the key "12" into a number
                $ids['k' . $value][] = $part['id'];
            }
        }

        return array_map(static fn (array $found): int => $found[0], array_filter($ids, static fn (array $found): bool => count($found) === 1));
    }
}
