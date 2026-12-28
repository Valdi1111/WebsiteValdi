<?php

namespace App\Tests\MangaBundle\Model\Ignore;

use App\MangaBundle\Model\Ignore\IgnoreFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a .mangaignore ignores, and the lines the site writes in it.
 */
class IgnoreFileTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool, ?string}> content, path, whether it is a folder, the line that
     *         ignores it
     */
    public static function rules(): iterable
    {
        yield 'a name' => ['Extras', 'Season 1/Extras', true, 'Extras'];
        yield 'not what is inside: whoever asks stops at the folder' => ['Extras', 'Extras/1.zip', false, null];
        yield 'a decimal' => ['*.5*', 'Chapter 10.5.cbz', false, '*.5*'];
        yield 'a decimal, deeper' => ['*.5*', 'Season 1/Chapter 3.5', true, '*.5*'];
        yield 'no decimal' => ['*.5*', 'Chapter 5.cbz', false, null];
        yield 'a chapter in a folder with a decimal' => ['*.5*', 'Season 1.5/Chapter 1.cbz', false, null];
        yield 'an exception' => ["*.5*\n!Chapter 10.5.cbz", 'Chapter 10.5.cbz', false, null];
        yield 'the last line decides' => ["!Chapter 10.5.cbz\n*.5*", 'Chapter 10.5.cbz', false, '*.5*'];
        yield 'folders only' => ['Extras/', 'Extras', true, 'Extras/'];
        yield 'folders only, a file' => ['Extras/', 'Extras', false, null];
        yield 'from the folder of the file only' => ['/Extras', 'Season 1/Extras', true, null];
        yield 'a comment' => ['# Extras', '# Extras', true, null];
        yield 'Windows' => ["# note\r\n*.5*\r\n", 'Chapter 1.5.zip', false, '*.5*'];
        yield 'what is right inside a folder, and not the folder' => ['Extras/*', 'Extras', true, null];
        yield 'an exception for a name with a "#"' => ["*\n!#1.zip", '#1.zip', false, null];
        yield 'spaces at the end' => ['Extras  ', 'Extras', true, 'Extras  '];
        yield 'a group without a backslash is a set of letters' => ['/[Group] Chapter 1.cbz', '[Group] Chapter 1.cbz', false, null];
    }

    #[DataProvider('rules')]
    public function testTheRules(string $content, string $path, bool $isFolder, ?string $line): void
    {
        $this->assertSame($line, new IgnoreFile($content)->match($path, $isFolder));
    }

    public function testAnEmptyFile(): void
    {
        foreach (['', "\n", " \t\r\n\n", "\xEF\xBB\xBF"] as $content) {
            $this->assertTrue(new IgnoreFile($content)->isEmpty(), json_encode($content) ?: 'BOM');
        }
        foreach (['# note', "\n#\n", 'Extras'] as $content) {
            $this->assertFalse(new IgnoreFile($content)->isEmpty());
        }
    }

    /**
     * @return iterable<array{string}>
     */
    public static function names(): iterable
    {
        foreach ([
            '[Group] Chapter 10.5 (v2).cbz', '!Chapter 1.cbz', '#1.cbz', 'Capitolo 1 - Perché?.cbz', 'a*b.cbz', 'name with a space at the end ',
            'Season 1/[G] 2.5.zip', 'back\\slash.zip', 'ends with a backslash\\', '[a-z].zip', '~$^+(1).zip', '第1話.zip', '**', '12',
        ] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('names')]
    public function testTheSiteIgnoresAndRestoresOneName(string $name): void
    {
        foreach ([true, false] as $isFolder) {
            $file = new IgnoreFile("# mine\n")->ignore([$name => $isFolder]);

            $this->assertNotNull($file->match($name, $isFolder), $file->content);
            foreach (['x' . $name, $name . 'x', 'Other/' . $name] as $other) {
                $this->assertNull($file->match($other, $isFolder), $other);
            }
            $this->assertSame("# mine\n", $file->restore($name, $isFolder)->content);

            $restored = new IgnoreFile("*\n")->restore($name, $isFolder);
            $this->assertNull($restored->match($name, $isFolder), $restored->content);
            $this->assertSame("*\n", $restored->ignore([$name => $isFolder])->content, 'The exception goes, and the rule is enough');
        }
    }

    public function testTheLines(): void
    {
        $file = new IgnoreFile('*.5*');

        $this->assertSame("*.5*\n/\\[G\\]\\ 1.zip\n", $file->ignore(['[G] 1.zip' => false])->content, 'On a line of its own');
        $this->assertSame('*.5*', $file->ignore(['1.5.zip' => false])->content, 'Already ignored');
        $this->assertSame("*.5*\n!/1.5.zip\n", $file->restore('1.5.zip', false)->content);
        $this->assertSame('', new IgnoreFile("/A.zip\r\n")->restore('A.zip', false)->content);
    }

    public function testManyNamesTogether(): void
    {
        $names = array_map(static fn (int $chapter): string => "Chapter $chapter.zip", range(1, 3000));
        $start = hrtime(true);

        $file = new IgnoreFile("*.5*\n!/Chapter\ 7.zip\n")->ignore(array_fill_keys(['12', ...$names, 'Chapter 3.5.zip'], false));

        $this->assertLessThan(2, (hrtime(true) - $start) / 1e9, 'Each name once, and not the file again for each one');
        $this->assertStringStartsWith("*.5*\n/12\n/Chapter\ 1.zip\n/Chapter\ 2.zip\n", $file->content);
        $this->assertSame(3002, substr_count($file->content, "\n"), 'Without the exception, and without the one that is already ignored');
        $this->assertNotNull($file->match('Chapter 3000.zip', false));
    }
}
