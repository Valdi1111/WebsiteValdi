<?php

namespace App\MangaBundle\Model;

use App\CoreBundle\Model\Library\FileMatcher;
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
        return FileMatcher::match(array_column($old, null, 'id'), array_column($new, null, 'id'), [
            static fn (array $part): string => $part['path'],
            static fn (array $part): string => $part['type']->stem($part['path']),
            static fn (array $part): ?string => $part['number'] === null ? null : $part['kind']->value . $part['number'],
        ]);
    }

    /**
     * @return Key
     */
    public static function key(Part $part): array
    {
        return ['id' => (int) $part->getId(), 'path' => $part->getPath(), 'type' => $part->getType(), 'kind' => $part->getKind(), 'number' => $part->getNumber()];
    }
}
