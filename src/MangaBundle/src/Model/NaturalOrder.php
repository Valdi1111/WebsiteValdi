<?php

namespace App\MangaBundle\Model;

/**
 * The order a person gives to names with numbers: "Chapter 2" before "Chapter 10", and "p9" before "p010". PHP's
 * strnatcasecmp() takes the zeros of "p02" for decimals, and puts it before "p1".
 */
final class NaturalOrder
{
    /**
     * @template T
     *
     * @param array<T>            $items
     * @param callable(T): string $name a name, or a path
     *
     * @return list<T>
     */
    public static function sort(array $items, callable $name): array
    {
        $keys = array_map(static fn (mixed $item): string => self::key($name($item)), $items);
        asort($keys, SORT_STRING);

        return array_map(static fn (int|string $index): mixed => $items[$index], array_keys($keys));
    }

    /**
     * A text to compare byte by byte.
     */
    public static function key(string $name): string
    {
        // The number of digits first: a longer number is greater. The original name breaks the ties
        $key = preg_replace_callback('/\d+/', static function (array $match): string {
            $digits = ltrim($match[0], '0');

            return sprintf('%03d%s', strlen($digits), $digits);
        }, mb_strtolower($name));

        // A folder before what only starts with its name: "ch1/2" before "ch1 bis/1"
        return strtr((string) $key, ['/' => "\x01"]) . "\0" . $name;
    }
}
