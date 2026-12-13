<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Service\Editor\LineDiff;
use PHPUnit\Framework\TestCase;

/**
 * The lines two texts have in common (Myers' diff, used by Mend to keep a file's own lines): as many as a longest
 * common subsequence, in order, each pair equal; the common start and end; giving up past the edits allowed.
 */
class LineDiffTest extends TestCase
{
    public function testTheMatchesAreALongestCommonSubsequence(): void
    {
        mt_srand(20261212);
        for ($run = 0; $run < 500; ++$run) {
            $a = $this->randomLines(mt_rand(0, 14));
            $b = $this->randomLines(mt_rand(0, 14));

            $pairs = LineDiff::matches($a, $b);

            $this->assertCount($this->lcsLength($a, $b), $pairs, json_encode([$a, $b]));
            $previous = [-1, -1];
            foreach ($pairs as [$i, $j]) {
                $this->assertSame($a[$i], $b[$j]);
                $this->assertGreaterThan($previous[0], $i);
                $this->assertGreaterThan($previous[1], $j);
                $previous = [$i, $j];
            }
        }
    }

    public function testALongTextWithAFewChanges(): void
    {
        $a = array_map(static fn (int $i): string => "line {$i}", range(0, 9999));
        $b = $a;
        $b[10] = 'changed';
        array_splice($b, 5000, 0, ['inserted', 'lines']);
        unset($b[9000]);
        $b = array_values($b);

        $pairs = LineDiff::matches($a, $b, 10);

        $this->assertCount(9998, $pairs);
        $this->assertSame([[0, 0], [9, 9], [11, 11]], [$pairs[0], $pairs[9], $pairs[10]]);
        $this->assertContains([5000, 5002], $pairs);
        $this->assertContains([9999, 10000], $pairs);
    }

    public function testItGivesUpPastTheEditsAllowed(): void
    {
        $a = ['a', 'b', 'c', 'd'];

        $this->assertNull(LineDiff::matches($a, ['w', 'x', 'y', 'z'], 7));
        $this->assertSame([], LineDiff::matches($a, ['w', 'x', 'y', 'z'], 8));
        $this->assertSame([[0, 0], [3, 3]], LineDiff::matches($a, ['a', 'x', 'y', 'd'], 4));
        $this->assertSame([], LineDiff::matches([], ['a']));
    }

    /**
     * @return list<string>
     */
    private function randomLines(int $count): array
    {
        $lines = [];
        for ($i = 0; $i < $count; ++$i) {
            $lines[] = ['', 'a', 'b', '</p>'][mt_rand(0, 3)];
        }

        return $lines;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private function lcsLength(array $a, array $b): int
    {
        $lengths = array_fill(0, count($a) + 1, array_fill(0, count($b) + 1, 0));
        for ($i = count($a) - 1; $i >= 0; --$i) {
            for ($j = count($b) - 1; $j >= 0; --$j) {
                $lengths[$i][$j] = $a[$i] === $b[$j] ? $lengths[$i + 1][$j + 1] + 1 : max($lengths[$i + 1][$j], $lengths[$i][$j + 1]);
            }
        }

        return $lengths[0][0];
    }
}
