<?php

namespace App\Tests\MangaBundle\Service\Ignore;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Service\Ignore\IgnoreEditor;
use App\MangaBundle\Service\MangaFolder;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * The files that "Ignore" and "Restore" write, on the disk.
 */
class IgnoreEditorTest extends TestCase
{
    private MangaFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        foreach (['A/Chapter 1.zip', 'A/Season 1/[G] 2.5.zip', 'A/Season 1/3.zip', 'B/Chapter 1.zip'] as $archive) {
            $this->fixture->archive($archive, ['1.jpg']);
        }
    }

    protected function tearDown(): void
    {
        chmod($this->fixture->root . '/A', 0777);
        $this->fixture->cleanup();
    }

    public function testEachLineInTheFileOfItsFolder(): void
    {
        $this->editor()->ignore($this->library(), ['A/Chapter 1.zip', 'A/Season 1/[G] 2.5.zip', 'B']);
        $this->editor()->ignore($this->library(), ['B', 'A/Season 1']);

        $this->assertSame("/B\n", $this->read(''));
        $this->assertSame("/Chapter\\ 1.zip\n/Season\\ 1/\\[G\\]\\ 2.5.zip\n/Season\\ 1\n", $this->read('A'));
        $this->assertSame(0664, fileperms($this->fixture->root . '/A/.mangaignore') & 0777, 'The user writes it too, through the group');
        $this->assertSame([], glob($this->fixture->root . '/{,A/}.mangaignore?*', GLOB_BRACE));
    }

    public function testAnEmptyFileStaysEmpty(): void
    {
        $this->fixture->file('A/.mangaignore', "\n");

        $this->editor()->ignore($this->library(), ['A/Chapter 1.zip']);

        $this->assertSame("\n", $this->read('A'), 'One line would bring back all the rest');
    }

    public function testTheLinesOfTheSiteGoAndTheFileWithTheLastOne(): void
    {
        $this->editor()->ignore($this->library(), ['A/Chapter 1.zip', 'A/Season 1', 'B']);

        $this->assertSame(['A/Chapter 1.zip'], $this->editor()->restore($this->library(), ['A/Chapter 1.zip']));
        $this->assertSame("/Season\\ 1\n", $this->read('A'));

        $this->assertSame(['A/Season 1', 'B'], $this->editor()->restore($this->library(), ['A/Season 1', 'A/Chapter 1.zip', 'B', 'B', 'C']), 'Not what was not ignored, or is not there');
        $this->assertNull($this->read('A'), 'Empty, it would ignore the whole folder');
        $this->assertNull($this->read(''));
    }

    public function testARuleOfTheUserGetsAnException(): void
    {
        $this->fixture->file('.mangaignore', "# mine\n*.5*");
        $this->fixture->file('A/.mangaignore', "*.zip\n");

        $this->assertSame(['A/Season 1/[G] 2.5.zip'], $this->editor()->restore($this->library(), ['A/Season 1/[G] 2.5.zip']));

        $this->assertSame("# mine\n*.5*\n!/A/Season\\ 1/\\[G\\]\\ 2.5.zip\n", $this->read(''));
        $this->assertSame("*.zip\n!/Season\\ 1/\\[G\\]\\ 2.5.zip\n", $this->read('A'), 'In every file that ignores it');
        $this->assertSame([], $this->editor()->restore($this->library(), ['A/Season 1/[G] 2.5.zip']));
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}> files, path, message
     */
    public static function refusals(): iterable
    {
        yield 'an empty file' => [['A/Season 1/.mangaignore' => ''], 'A/Season 1', '"A/Season 1/.mangaignore" is empty, so its whole folder is ignored: delete the file to bring it back.'];
        yield 'the empty file of the library' => [['.mangaignore' => " \n"], 'A', '".mangaignore" is empty, so its whole folder is ignored: delete the file to bring it back.'];
        yield 'inside an ignored folder' => [['A/.mangaignore' => 'Season*'], 'A/Season 1/3.zip', '"A/Season 1/3.zip" is in "A/Season 1", which the rule "Season*" of "A/.mangaignore" ignores: restore that folder first.'];
        yield 'a rule that also ignores all that is inside' => [['A/.mangaignore' => '*'], 'A/Season 1', 'The rule "*" of "A/.mangaignore" ignores "A/Season 1" and what is inside: change it in the file.'];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('refusals')]
    public function testWhatCannotBeRestoredFromTheSite(array $files, string $path, string $message): void
    {
        foreach ($files as $name => $content) {
            $this->fixture->file($name, $content);
        }
        $this->fixture->file('B/.mangaignore', '/Chapter\ 1.zip');

        $this->assertRefused($message, fn () => $this->editor()->restore($this->library(), ['B/Chapter 1.zip', $path]));

        $this->assertSame('/Chapter\ 1.zip', $this->read('B'), 'No file is written');
        foreach ($files as $name => $content) {
            $this->assertStringEqualsFile($this->fixture->root . '/' . $name, $content);
        }
    }

    public function testPathsThatLeadOutside(): void
    {
        $outside = new MangaFixture();
        $outside->archive('X/1.zip', ['1.jpg']);
        $outside->file('.mangaignore', '*.zip');
        symlink($outside->root, $this->fixture->root . '/Link');
        $name = basename($outside->root);

        $this->assertSame([], $this->editor()->restore($this->library(), ["../$name/X/1.zip", 'Link/X/1.zip', '/etc/passwd', '', '.', 'A/../B', '.mangaignore']));

        $this->assertStringEqualsFile($outside->root . '/.mangaignore', '*.zip');
        $outside->cleanup();
    }

    public function testANameNoRuleCanSay(): void
    {
        $this->fixture->archive("A/two\nlines.zip", ['1.jpg']);

        $this->assertRefused('it has a line break', fn () => $this->editor()->ignore($this->library(), ['A/Chapter 1.zip', "A/two\nlines.zip"]), 'has a line break in its name');
        $this->assertNull($this->read('A'));
    }

    public function testAFolderThatCannotBeWritten(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('root writes everywhere');
        }
        chmod($this->fixture->root . '/A', 0555);

        $this->assertRefused('The site cannot write the file "A/.mangaignore": it needs the permission to write in its folder.', fn () => $this->editor()->ignore($this->library(), ['B', 'A/Chapter 1.zip']));

        $this->assertNull($this->read(''), 'Nor the other one');
    }

    public function testALinkIsNotWritten(): void
    {
        $target = $this->fixture->file('target', 'mine');
        symlink($target, $this->fixture->root . '/A/.mangaignore');

        $this->assertRefused('The site cannot write the file "A/.mangaignore"', fn () => $this->editor()->ignore($this->library(), ['A/Chapter 1.zip']), 'The site cannot write the file "A/.mangaignore"');

        $this->assertStringEqualsFile($target, 'mine');
    }

    private function assertRefused(string $message, callable $action, ?string $part = null): void
    {
        try {
            $action();
            $this->fail('Not refused');
        } catch (MangaException $e) {
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getStatusCode());
            $part === null ? $this->assertSame($message, $e->getMessage()) : $this->assertStringContainsString($part, $e->getMessage());
            $this->assertStringNotContainsString($this->fixture->root, $e->getMessage());
        }
    }

    private function library(): Library
    {
        return MangaFixture::library(1, $this->fixture->root);
    }

    private function editor(): IgnoreEditor
    {
        return new IgnoreEditor(new MangaFolder(), new LockFactory(new InMemoryStore()));
    }

    private function read(string $folder): ?string
    {
        $file = rtrim($this->fixture->root . '/' . $folder, '/') . '/.mangaignore';

        return is_file($file) ? (string) file_get_contents($file) : null;
    }
}
