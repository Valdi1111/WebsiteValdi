<?php

namespace App\CoreBundle\Model\Library;

/**
 * Finds the files of a folder in another one, which is the same folder renamed or moved: "Relink" of a series of the manga
 * and of a shelf of the books.
 */
final class FileMatcher
{
    /**
     * @template Old of array-key
     * @template New of array-key
     * @template T
     *
     * @param array<Old, T>               $old
     * @param array<New, T>               $new
     * @param list<callable(T): ?string> $keys what tells that two files are the same one, the surest first; null for a file
     *                                         without it. A key counts only when one file of each side has it
     *
     * @return array<Old, New>
     */
    public static function match(array $old, array $new, array $keys): array
    {
        $matches = $taken = [];
        foreach ($keys as $key) {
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
     * @return array<string, array-key> the index of the file by its key, for the keys that one file has
     */
    private static function unique(array $files, callable $key): array
    {
        $ids = [];
        foreach ($files as $id => $file) {
            $value = $key($file);
            if ($value !== null) {
                // With a letter in front: PHP turns the key "12" into a number
                $ids['k' . $value][] = $id;
            }
        }

        return array_map(static fn (array $found): int|string => $found[0], array_filter($ids, static fn (array $found): bool => count($found) === 1));
    }
}
