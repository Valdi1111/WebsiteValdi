<?php

namespace App\Tests\CoreBundle\Model\Library;

use App\CoreBundle\Model\Library\FileMatcher;
use PHPUnit\Framework\TestCase;

/**
 * Which files of two folders are the same ones: the surest key first, and only a key that one file of each side has.
 */
class FileMatcherTest extends TestCase
{
    public function testTheSurestKeyFirst(): void
    {
        $old = [1 => 'a/one', 2 => 'b/two', 3 => 'three', 4 => '4'];
        $new = ['x' => 'b/one', 'y' => 'a/one', 'z' => 'c/two', 'w' => '4'];

        $this->assertSame([1 => 'y', 4 => 'w', 2 => 'z'], $this->match($old, $new));
    }

    public function testAKeyOfSeveralFilesMatchesNone(): void
    {
        $this->assertSame([], $this->match([1 => 'a/one', 2 => 'b/one'], [1 => 'c/one']));
        $this->assertSame([], $this->match([1 => 'a/one'], [1 => 'b/one', 2 => 'c/one']));
        // Not among the ones that are left after the first key
        $this->assertSame([1 => 1], $this->match([1 => 'a/one', 2 => 'b/one'], [1 => 'a/one', 2 => 'c/one']));
    }

    public function testAFileWithoutTheKey(): void
    {
        $this->assertSame([], FileMatcher::match(['a'], ['a'], [static fn (): ?string => null]));
    }

    /**
     * By path, then by name.
     *
     * @param array<array-key, string> $old
     * @param array<array-key, string> $new
     *
     * @return array<array-key, array-key>
     */
    private function match(array $old, array $new): array
    {
        return FileMatcher::match($old, $new, [static fn (string $path): string => $path, static fn (string $path): string => basename($path)]);
    }
}
