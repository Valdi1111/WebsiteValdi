<?php

namespace App\Tests\CoreBundle\Service\FileManager;

use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Model\FileManager\FileManagerRoot;
use App\CoreBundle\Model\FileManager\FileSearchResult;
use App\CoreBundle\Service\FileManager\FileSearcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The search by name in a file manager, on a temporary folder: which names match, their order, the limits of results
 * and time, links and folders that cannot be read.
 */
class FileSearcherTest extends TestCase
{
    private string $tempDir;
    private string $root;
    private Filesystem $fs;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->tempDir = sys_get_temp_dir().'/file-searcher-'.bin2hex(random_bytes(4));
        $this->root = $this->tempDir.'/root';
        $this->fs->mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->tempDir);
    }

    private function files(string ...$paths): void
    {
        foreach ($paths as $path) {
            $this->fs->dumpFile($this->root.$path, '');
        }
    }

    private function search(string $text, string $folder = '/', int $maxResults = 200, ?ClockInterface $clock = null): FileSearchResult
    {
        return new FileSearcher($clock ?? new MockClock(), $maxResults)->search(new FileManagerRoot($this->root), $folder, $text);
    }

    /**
     * @param list<string> $paths
     */
    private function among(array $paths, ?string $text = null, string $folder = '/', int $maxResults = 200, ?ClockInterface $clock = null): FileSearchResult
    {
        return new FileSearcher($clock ?? new MockClock(), $maxResults)->among(new FileManagerRoot($this->root), $folder, $paths, $text);
    }

    /**
     * @return list<string> the paths found, a folder with a "/" at its end
     */
    private static function paths(FileSearchResult $result): array
    {
        return array_map(
            static fn (array $found): string => rtrim($found['folder'], '/').'/'.$found['entry']->getFilename().($found['isFolder'] ? '/' : ''),
            $result->entries,
        );
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function texts(): iterable
    {
        yield 'every word, in any order' => ['loop 3 time', ['/Saga/Time Loop - 03.mkv', '/Saga/Time.Loop.13.mkv']];
        yield 'part of a word' => ['oop', ['/Saga/Time Loop - 03.mkv', '/Saga/Time Loop - 04.mkv', '/Saga/Time.Loop.13.mkv']];
        yield 'case' => ['TIME LOOP - 04', ['/Saga/Time Loop - 04.mkv']];
        yield 'accents not typed' => ['citta perche', ['/Città perché.txt']];
        yield 'accents typed' => ['CITTÀ', ['/Città perché.txt', '/Citta plain.txt']];
        yield 'an accent written as a letter and a mark' => ['pokemon', ["/Poke\u{0301}mon.txt"]];
        yield 'the same accent in one character' => ['pokémon', ["/Poke\u{0301}mon.txt"]];
        yield 'Japanese' => ['時間', ['/時間ループ.txt']];
        yield 'a Japanese mark is another letter' => ['ルーフ', []];
        yield 'a folder' => ['saga', ['/Saga/']];
        yield 'a word in the folder above' => ['saga loop 03', ['/Saga/Time Loop - 03.mkv']];
        yield 'the folder alone does not list its files' => ['SAGA', ['/Saga/']];
        yield 'one word missing' => ['time loop 99', []];
        yield 'plain text, not a pattern' => ['.*', []];
        yield 'a dot file, listed too' => ['plex', ['/Saga/.plexmatch']];
        yield 'spaces around and between' => ["  time \t 04 ", ['/Saga/Time Loop - 04.mkv']];
        yield 'a name that is not UTF-8 is left out' => ['latin', []];
        yield 'a sigma at the end of a word' => ['ΟΔΟΣ', ['/ΟΔΟΣ.txt', '/οδος 2.txt']];
        yield 'letters without a capital of their own' => ['STRASSE', ['/straße.txt']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('texts')]
    public function testNamesThatMatch(string $text, array $expected): void
    {
        $this->files(
            '/Saga/Time Loop - 03.mkv', '/Saga/Time Loop - 04.mkv', '/Saga/Time.Loop.13.mkv', '/Saga/.plexmatch',
            '/Città perché.txt', '/Citta plain.txt', "/Poke\u{0301}mon.txt", '/時間ループ.txt', "/latin \xe8.txt",
            '/ΟΔΟΣ.txt', '/οδος 2.txt', '/straße.txt',
        );

        $result = $this->search($text);

        self::assertEqualsCanonicalizing($expected, self::paths($result));
        self::assertSame(count($expected), $result->total);
        self::assertFalse($result->isTruncated());
        self::assertFalse($result->incomplete);
    }

    public function testTheBestMatchesComeFirst(): void
    {
        $this->files(
            '/A/B/Loop 1.txt', '/A/Loop 10.txt', '/A/Loop 2.txt', '/A/the loop.txt', '/Z loop.txt', '/loop.txt', '/Loops/x.txt',
        );

        // Names that start with the text, then fewer folders, then the natural order
        self::assertSame(
            ['/loop.txt', '/Loops/', '/A/Loop 2.txt', '/A/Loop 10.txt', '/A/B/Loop 1.txt', '/Z loop.txt', '/A/the loop.txt'],
            self::paths($this->search('loop')),
        );
    }

    /**
     * "frieren 03" finds "03.mkv" in the folder "Frieren": each word is in the name or in a folder above, one at least in
     * the name.
     */
    public function testTheFoldersAboveCompleteTheName(): void
    {
        $this->files(
            '/Frieren/Stagione 1/03.mkv', '/Frieren/Stagione 1/04.mkv', '/Frieren/Stagione 2/03.mkv', '/Frieren/Frieren 03.jpg',
            '/Other/03.mkv', '/Other/Frieren.txt', '/Z/Y/X/03 of Frieren.txt',
        );

        // Every word in the name first, however deep, then the names that need the folders
        self::assertSame(
            ['/Frieren/Frieren 03.jpg', '/Z/Y/X/03 of Frieren.txt', '/Frieren/Stagione 1/03.mkv', '/Frieren/Stagione 2/03.mkv'],
            self::paths($this->search('frieren 03')),
        );
        // From several folders, in any order
        self::assertSame(['/Frieren/Stagione 1/03.mkv'], self::paths($this->search('03 1 FRIÉREN stag')));
        // Not its episodes: nothing of the text is in their names
        self::assertSame(['/Frieren/', '/Frieren/Frieren 03.jpg', '/Other/Frieren.txt', '/Z/Y/X/03 of Frieren.txt'], self::paths($this->search('frieren')));
        self::assertSame(['/Other/Frieren.txt'], self::paths($this->search('frieren other')));
        // In one folder its own path counts too
        self::assertSame(['/Frieren/Stagione 1/03.mkv'], self::paths($this->search('frieren 1 03', '/Frieren/Stagione 1')));
        self::assertSame([], self::paths($this->search('frieren stagione', '/Frieren/Stagione 1')));
    }

    public function testAmongSomeFilesOnlyTheOnesThatAreThere(): void
    {
        $this->files('/Frieren/03.mkv', '/Frieren/04.mkv', '/Frieren 2/03.mkv', '/z.txt', '/not given.txt');
        $this->fs->dumpFile($this->tempDir.'/outside/secret.txt', '');
        symlink($this->tempDir.'/outside', $this->root.'/outside');
        $given = ['/z.txt', '/Frieren/04.mkv', '/Frieren', '/Frieren/03.mkv', '/Frieren 2/03.mkv', '/gone.txt', '/outside/secret.txt', '/outside'];

        $result = $this->among($given);
        self::assertSame(['/Frieren/', '/z.txt', '/Frieren/03.mkv', '/Frieren/04.mkv', '/Frieren 2/03.mkv'], self::paths($result));
        self::assertSame([5, 3, false, false], [$result->total, $result->missing, $result->isTruncated(), $result->incomplete]);

        // With a text, as in a search
        self::assertSame(['/Frieren/03.mkv', '/Frieren 2/03.mkv'], self::paths($this->among($given, 'FRIEREN 03')));
        self::assertSame(['/Frieren/'], self::paths($this->among($given, 'frieren')));
        // Below a folder: not the folder itself, nor one whose name starts the same
        self::assertSame(['/Frieren/03.mkv', '/Frieren/04.mkv'], self::paths($this->among($given, folder: '/Frieren')));
        self::assertSame([], self::paths($this->among([])));
    }

    public function testAmongTooManyFilesOrOutOfTime(): void
    {
        $this->files('/1.txt', '/2.txt', '/3.txt', '/4.txt');
        $given = ['/4.txt', '/3.txt', '/2.txt', '/1.txt'];

        $result = $this->among($given, maxResults: 2);
        self::assertSame(['/1.txt', '/2.txt'], self::paths($result));
        self::assertSame([4, true, false], [$result->total, $result->isTruncated(), $result->incomplete]);

        // The clock is looked at when it starts, then once per file
        $result = $this->among($given, clock: self::clockThatRuns());
        self::assertSame(['/1.txt', '/2.txt'], self::paths($result));
        self::assertTrue($result->incomplete);
    }

    public function testOnlyBelowTheFolder(): void
    {
        $this->files('/A/deep/one.txt', '/A/one.txt', '/B/one.txt', '/one.txt');

        self::assertSame(['/A/one.txt', '/A/deep/one.txt'], self::paths($this->search('one', '/A')));
    }

    public function testTooManyResultsKeepTheBestAndTheCount(): void
    {
        // More than the matches kept in memory at a time
        foreach (range(1, 5200) as $number) {
            touch($this->root.'/an episode '.$number.'.mkv');
        }
        $this->files('/Z/episode 2.mkv', '/Z/episode 10.mkv');

        $result = $this->search('episode', maxResults: 3);

        self::assertSame(['/Z/episode 2.mkv', '/Z/episode 10.mkv', '/an episode 1.mkv'], self::paths($result));
        self::assertSame(5202, $result->total);
        self::assertTrue($result->isTruncated());
        self::assertFalse($result->incomplete);
    }

    public function testOutOfTimeItAnswersWithWhatItFound(): void
    {
        $this->files('/one.txt', '/A/one.txt', '/A/B/one.txt', '/A/B/C/one.txt');

        // The clock is looked at when the search starts, then once per folder
        $result = $this->search('one', clock: self::clockThatRuns());

        self::assertSame(['/one.txt', '/A/one.txt'], self::paths($result));
        self::assertTrue($result->incomplete);
        self::assertFalse($result->isTruncated());
    }

    public function testTheTimeAlsoEndsInsideOneHugeFolder(): void
    {
        foreach (range(1, 2500) as $number) {
            touch($this->root.'/episode '.$number.'.mkv');
        }

        $result = $this->search('episode', clock: self::clockThatRuns());

        self::assertTrue($result->incomplete);
        // At the start, for the folder, after 1000 entries and after 2000: the fourth look is out of time
        self::assertSame(2000, $result->total);
    }

    /**
     * Two seconds more every time it is looked at: the five seconds of a search end at the fourth look.
     */
    private static function clockThatRuns(): ClockInterface
    {
        return new class implements ClockInterface {
            private int $looks = 0;

            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('@'.(2 * $this->looks++));
            }
        };
    }

    public function testWhatTheListingsLeaveOutIsNotFound(): void
    {
        $this->files('/x/.git/book-config', '/x/CVS/book 2.txt', '/x/book.txt', '/y/book.git', '/y/CVS');
        symlink($this->root.'/x/.git', $this->root.'/y/.svn');
        posix_mkfifo($this->root.'/x/book.fifo', 0600);

        $result = $this->search('book');
        self::assertSame(['/x/book.txt', '/y/book.git'], self::paths($result));
        self::assertSame(2, $result->total);
        self::assertSame([], self::paths($this->search('.svn')));
        // Only the folders: a file can have such a name
        self::assertSame(['/y/CVS'], self::paths($this->search('cvs')));
    }

    public function testNothingIsFoundInAFolderWhoseNameIsNotUtf8(): void
    {
        $this->files("/caf\xe9/book.epub", "/caf\xe9/deep/book.epub", '/book.epub');

        self::assertSame(['/book.epub'], self::paths($this->search('book')));
    }

    public function testLinksAreShownAsInTheListingsAndNothingIsFoundTwice(): void
    {
        $this->files('/dir/note.txt', '/dir/sub/note 2.txt');
        $this->fs->dumpFile($this->tempDir.'/outside/note secret.txt', '');
        symlink($this->root.'/dir', $this->root.'/note link');
        symlink($this->root.'/dir/note.txt', $this->root.'/note file link.txt');
        // Never followed, never shown: outside the root, broken
        symlink($this->tempDir.'/outside', $this->root.'/note outside');
        symlink($this->tempDir.'/outside/note secret.txt', $this->root.'/note outside.txt');
        symlink($this->root.'/nothing', $this->root.'/note broken');
        // Loops
        symlink($this->root, $this->root.'/dir/sub/up note');
        symlink($this->root.'/dir', $this->root.'/dir/sub/here');

        $result = $this->search('note');

        self::assertSame(['/note file link.txt', '/note link/', '/dir/note.txt', '/dir/sub/note 2.txt', '/dir/sub/up note/'], self::paths($result));
        self::assertSame(5, $result->total);
        // In one folder, a link that leads above it does not widen the search
        self::assertSame(['/dir/sub/note 2.txt', '/dir/sub/up note/'], self::paths($this->search('note', '/dir/sub')));

        // One that leads to another folder is entered: what is there cannot be found by its own path
        $this->files('/other/deep/note 3.txt');
        symlink($this->root.'/other', $this->root.'/dir/sub/more');
        symlink($this->root.'/dir', $this->root.'/other/deep/back');
        self::assertSame(
            ['/dir/sub/note 2.txt', '/dir/sub/more/deep/note 3.txt', '/dir/sub/up note/'],
            self::paths($this->search('note', '/dir/sub')),
        );
    }

    public function testAFolderThatCannotBeReadIsSkipped(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root reads everything');
        }
        $this->files('/closed/one.txt', '/open/one.txt');
        chmod($this->root.'/closed', 0);

        try {
            self::assertSame(['/open/one.txt'], self::paths($this->search('one')));
            self::assertSame(['/closed/'], self::paths($this->search('closed')));
        } finally {
            chmod($this->root.'/closed', 0755);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedTexts(): iterable
    {
        yield 'empty' => ['', 'at least 2 characters'];
        yield 'spaces' => ['   ', 'at least 2 characters'];
        yield 'one character' => [' a ', 'at least 2 characters'];
        yield 'one character of three bytes' => ['時', 'at least 2 characters'];
        yield 'too long' => [str_repeat('a', 201), 'at most 200 characters'];
        yield 'not UTF-8' => ["caf\xe9", 'not valid'];
    }

    #[DataProvider('refusedTexts')]
    public function testTextsThatCannotBeSearched(string $text, string $message): void
    {
        try {
            $this->search($text);
            self::fail('The text must be refused.');
        } catch (FileManagerException $e) {
            self::assertSame(400, $e->getStatusCode());
            self::assertStringContainsString($message, $e->getMessage());
        }
    }
}
