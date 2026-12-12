<?php

namespace App\BooksBundle\Service\Editor;

/**
 * The lines two texts have in common, in order (a longest common subsequence), with Myers' diff: Mend uses it to
 * keep a file's own lines wherever its mended text says the same (XhtmlMender).
 *
 * The common start and end are matched first, so a file with a few changes costs little whatever its length. Myers'
 * algorithm then keeps one row of furthest reaches per edit (about edits² integers in all): past $maxEdits insertions
 * and deletions it gives up (null), which bounds the memory of a file Mend rewrote throughout.
 */
final class LineDiff
{
    /**
     * @param list<string> $a
     * @param list<string> $b
     *
     * @return list<array{int, int}>|null the matched lines [index in $a, index in $b], in order; null when more than
     *   $maxEdits lines would have to be inserted or deleted
     */
    public static function matches(array $a, array $b, int $maxEdits = 1000): ?array
    {
        $n = count($a);
        $m = count($b);
        $start = 0;
        while ($start < $n && $start < $m && $a[$start] === $b[$start]) {
            ++$start;
        }
        $endA = $n;
        $endB = $m;
        while ($endA > $start && $endB > $start && $a[$endA - 1] === $b[$endB - 1]) {
            --$endA;
            --$endB;
        }

        $middle = self::myers(array_slice($a, $start, $endA - $start), array_slice($b, $start, $endB - $start), $maxEdits);
        if ($middle === null) {
            return null;
        }
        $pairs = [];
        for ($i = 0; $i < $start; ++$i) {
            $pairs[] = [$i, $i];
        }
        foreach ($middle as [$i, $j]) {
            $pairs[] = [$i + $start, $j + $start];
        }
        for ($i = $endA, $j = $endB; $i < $n; ++$i, ++$j) {
            $pairs[] = [$i, $j];
        }

        return $pairs;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     *
     * @return list<array{int, int}>|null
     */
    private static function myers(array $a, array $b, int $maxEdits): ?array
    {
        $n = count($a);
        $m = count($b);
        if ($n === 0 || $m === 0) {
            return [];
        }
        // Lines as integers: comparing them is then cheap whatever their length
        $ids = [];
        $idsA = [];
        foreach ($a as $line) {
            $idsA[] = $ids[$line] ??= count($ids);
        }
        $idsB = [];
        foreach ($b as $line) {
            $idsB[] = $ids[$line] ??= count($ids);
        }

        // $v[$k + $offset]: the furthest x reached on diagonal k (x - y). $trace keeps, before each edit d, the
        // diagonals -d - 1 to d + 1 only, as plain lists: about edits² integers in all
        $max = min($n + $m, $maxEdits);
        $offset = $max + 1;
        $v = array_fill(0, 2 * $max + 3, 0);
        $trace = [];
        for ($d = 0; $d <= $max; ++$d) {
            $trace[] = array_slice($v, $offset - $d - 1, 2 * $d + 3);
            for ($k = -$d; $k <= $d; $k += 2) {
                $x = $k === -$d || ($k !== $d && $v[$offset + $k - 1] < $v[$offset + $k + 1]) ? $v[$offset + $k + 1] : $v[$offset + $k - 1] + 1;
                $y = $x - $k;
                while ($x < $n && $y < $m && $idsA[$x] === $idsB[$y]) {
                    ++$x;
                    ++$y;
                }
                $v[$offset + $k] = $x;
                if ($x >= $n && $y >= $m) {
                    return self::backtrack($trace, $n, $m);
                }
            }
        }

        return null;
    }

    /**
     * The diagonal moves of the shortest edit, from the end back to the start: the matched lines.
     *
     * @param list<list<int>> $trace for each edit d, the furthest x of diagonals -d - 1 to d + 1
     *
     * @return list<array{int, int}>
     */
    private static function backtrack(array $trace, int $x, int $y): array
    {
        $pairs = [];
        for ($d = count($trace) - 1; $d >= 0; --$d) {
            $v = $trace[$d];
            $k = $x - $y;
            // Diagonal k of edit d is at index k + d + 1
            $previousK = $k === -$d || ($k !== $d && $v[$k + $d] < $v[$k + $d + 2]) ? $k + 1 : $k - 1;
            $previousX = $v[$previousK + $d + 1];
            $previousY = $previousX - $previousK;
            while ($x > $previousX && $y > $previousY) {
                --$x;
                --$y;
                $pairs[] = [$x, $y];
            }
            $x = $previousX;
            $y = $previousY;
        }

        return array_reverse($pairs);
    }
}
