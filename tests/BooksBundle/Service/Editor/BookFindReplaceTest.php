<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookEditSession;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\EditorConflictException;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Model\Api\EditorReplaceFileInput;
use App\BooksBundle\Model\Api\EditorSearchInput;
use App\BooksBundle\Model\EditorSearchScope;
use App\BooksBundle\Model\Epub\EpubArchive;
use App\BooksBundle\Repository\BookEditSessionRepository;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\CoverWarmup;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\Editor\BookFindReplace;
use App\BooksBundle\Service\Editor\EpubPacker;
use App\BooksBundle\Service\Editor\EpubTreeBuilder;
use App\BooksBundle\Service\Editor\EpubWorkspace;
use App\BooksBundle\Service\Epub\EpubMetadataExtractor;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\CoreBundle\Entity\User;
use App\Tests\BooksBundle\Epub\EpubFixture;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Find and replace (README §6.11) on a book open in the editor, with the real workspace, tree builder and package
 * reader, the database replaced by an in-memory session (as in BookEditorTest):
 * - the dry run: the files of each scope in Book Browser order (the spine first; by extension and zip order without
 *   a package that parses), the line and column of each match
 *   in UTF-16 units, the text around it cut on whole characters, the replacement, the ETag of each file, the cap;
 *   files that are not UTF-8 or too large skipped, a pattern PCRE stops on reported for its file only; nothing written;
 * - normal and regex mode, case, "dot matches newline", groups in the replacement;
 * - Replace: through BookEditor::change() (the files written with their ETag, the session dirty), unticked matches
 *   kept, the byte order mark and Windows line breaks kept, nothing written when nothing changes, and all or nothing
 *   when a file changed since the search (409) or cannot be replaced;
 * - an invalid pattern is an EditorException before any file is read.
 */
class BookFindReplaceTest extends TestCase
{
    private const int BOOK_ID = 7;
    private const string OPF = 'OEBPS/content.opf';
    private const string A = 'OEBPS/Text/a.xhtml';
    private const string B = 'OEBPS/Text/b.xhtml';
    private const string CRLF = 'OEBPS/Text/crlf.xhtml';
    private const string LATIN1 = 'OEBPS/Text/latin1.xhtml';
    private const string STYLE = 'OEBPS/Styles/style.css';
    private const string NCX = 'OEBPS/toc.ncx';
    private const string COVER = 'OEBPS/Images/cover.png';

    private EpubFixture $fixture;
    private Book $book;
    private EpubWorkspace $workspace;
    private ?BookEditSession $session = null;
    /** @var list<string> */
    private array $published = [];

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $library = (new Library())->setName('Test')->setBasePath($this->fixture->path('library'));
        (new \ReflectionProperty(Library::class, 'id'))->setValue($library, 3);
        $this->book = (new Book())->setUrl('/Book.epub')->setLibrary($library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($this->book, self::BOOK_ID);
        $this->workspace = new EpubWorkspace($this->fixture->path('share'));
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    /**
     * An EPUB 2 with an NCX: b.xhtml first in the spine, a.xhtml second (the zip has them the other way round), a
     * chapter with a byte order mark and Windows line breaks, one in Latin-1, a style sheet and a cover.
     *
     * @param array<string, string> $entries replacing the default ones
     */
    private function createBook(array $entries = []): void
    {
        $opf = <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <package xmlns="http://www.idpf.org/2007/opf" version="2.0" unique-identifier="uid">
              <metadata xmlns:dc="http://purl.org/dc/elements/1.1/">
                <dc:identifier id="uid">urn:uuid:12345678-1234-1234-1234-123456789abc</dc:identifier>
                <dc:title>Find me</dc:title>
                <dc:language>en</dc:language>
              </metadata>
              <manifest>
                <item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>
                <item id="a" href="Text/a.xhtml" media-type="application/xhtml+xml"/>
                <item id="b" href="Text/b.xhtml" media-type="application/xhtml+xml"/>
                <item id="crlf" href="Text/crlf.xhtml" media-type="application/xhtml+xml"/>
                <item id="latin" href="Text/latin1.xhtml" media-type="application/xhtml+xml"/>
                <item id="css" href="Styles/style.css" media-type="text/css"/>
                <item id="cover" href="Images/cover.png" media-type="image/png"/>
              </manifest>
              <spine toc="ncx">
                <itemref idref="b"/>
                <itemref idref="a"/>
                <itemref idref="crlf"/>
                <itemref idref="latin"/>
              </spine>
            </package>
            XML;
        $this->fixture->create($opf, $entries + [
            self::A => "<p>one</p>\n<p>two cat</p>\n<p>\u{1F600} cat</p>\n",
            self::B => "<p>The cat sat.</p>\n<p>A CAT and a cat.</p>\n",
            self::CRLF => "\u{FEFF}<p>cat</p>\r\n<p>dog</p>\r\n",
            self::LATIN1 => "<p>cat caf\xE9</p>\n",
            self::STYLE => "p.cat { margin: 0; }\n",
            self::NCX => "<ncx><navMap><navPoint><navLabel><text>cat chapter</text></navLabel></navPoint></navMap></ncx>\n",
            self::COVER => EpubFixture::PNG,
        ], 'library/Book.epub', self::OPF);
    }

    public function testTheDryRunListsTheMatchesOfTheHtmlFilesInSpineOrder(): void
    {
        $this->createBook();
        [$editor, $findReplace] = $this->open();

        $result = $findReplace->search($this->book, new EditorSearchInput(find: 'cat', replace: 'dog'));

        $this->assertSame([
            [self::B, 0, 1, 8, '<p>The ', 'cat', ' sat.</p>', 'dog'],
            [self::B, 1, 2, 6, '<p>A ', 'CAT', ' and a cat.</p>', 'dog'],
            [self::B, 2, 2, 16, '<p>A CAT and a ', 'cat', '.</p>', 'dog'],
            [self::A, 0, 2, 8, '<p>two ', 'cat', '</p>', 'dog'],
            // The emoji counts two, as in JavaScript and CodeMirror
            [self::A, 1, 3, 7, "<p>\u{1F600} ", 'cat', '</p>', 'dog'],
            // Without the byte order mark
            [self::CRLF, 0, 1, 4, '<p>', 'cat', '</p>', 'dog'],
        ], array_map(static fn (array $row): array => array_values($row), $result['matches']));
        $this->assertSame(6, $result['total']);
        $this->assertFalse($result['capped']);
        $this->assertSame([
            ['path' => self::B, 'etag' => sha1_file($this->contentPath(self::B)), 'count' => 3],
            ['path' => self::A, 'etag' => sha1_file($this->contentPath(self::A)), 'count' => 2],
            ['path' => self::CRLF, 'etag' => sha1_file($this->contentPath(self::CRLF)), 'count' => 1],
        ], $result['files']);
        $this->assertSame(3, $result['searched']);
        $this->assertSame([self::LATIN1], array_column($result['skipped'], 'path'));
        $this->assertSame('not_utf8', $result['skipped'][0]['reason']);
        // A dry run writes nothing
        $this->assertSame(0, $editor->getState($this->book)['modified_count']);
        $this->assertFalse($this->session->isDirty());
        $this->assertNotFalse(json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testEachScopeHasItsFiles(): void
    {
        $this->createBook();
        [, $findReplace] = $this->open();
        $paths = fn (EditorSearchScope $scope, string $find = 'cat', ?string $path = null): array => array_column(
            $findReplace->search($this->book, new EditorSearchInput(find: $find, scope: $scope, path: $path))['files'],
            'path',
        );

        $this->assertSame([self::STYLE], $paths(EditorSearchScope::Css));
        $this->assertSame([self::NCX], $paths(EditorSearchScope::Ncx));
        $this->assertSame([self::OPF], $paths(EditorSearchScope::Opf, 'Find me'));
        // Book Browser order: Text in spine order, Styles, the package document and the NCX, Misc ("application/...")
        $this->assertSame([self::B, self::A, self::CRLF, self::STYLE, self::OPF, self::NCX, 'META-INF/container.xml'], $paths(EditorSearchScope::All));
        $this->assertSame([self::A], $paths(EditorSearchScope::Current, 'cat', self::A));
        $this->assertSame([], $paths(EditorSearchScope::Html, 'Find me'), 'the package document is not an HTML file');
    }

    public function testTheCurrentFileMustBeATextFileOfTheBook(): void
    {
        $this->createBook();
        [, $findReplace] = $this->open();

        try {
            $findReplace->search($this->book, new EditorSearchInput(find: 'x', scope: EditorSearchScope::Current, path: self::COVER));
            $this->fail('An image was searched.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('not a text file', $e->getMessage());
        }
        $this->expectException(EditorNotFoundException::class);
        $findReplace->search($this->book, new EditorSearchInput(find: 'x', scope: EditorSearchScope::Current, path: 'OEBPS/none.xhtml'));
    }

    public function testCaseRegexAndDotAll(): void
    {
        $this->createBook();
        [, $findReplace] = $this->open();
        $total = fn (EditorSearchInput $search): int => $findReplace->search($this->book, $search)['total'];

        $this->assertSame(6, $total(new EditorSearchInput(find: 'cat')));
        $this->assertSame(5, $total(new EditorSearchInput(find: 'cat', caseSensitive: true)));
        $this->assertSame(0, $total(new EditorSearchInput(find: 'c.t')), 'normal mode finds the dot itself');
        $this->assertSame(6, $total(new EditorSearchInput(find: 'c.t', regex: true)));
        $this->assertSame(0, $total(new EditorSearchInput(find: 'one</p>.<p>two', regex: true)));
        $this->assertSame(1, $total(new EditorSearchInput(find: 'one</p>.<p>two', regex: true, dotAll: true)));

        // A match over two lines is shown from its first line, with its line break
        $row = $findReplace->search($this->book, new EditorSearchInput(find: 'one</p>\n<p>(two)', replace: '[$1]', regex: true))['matches'][0];
        $this->assertSame([self::A, 1, 4, "one</p>\n<p>two", '[two]'], [$row['path'], $row['line'], $row['column'], $row['match'], $row['replacement']]);
        // The lines of the next matches are counted on from it
        $rows = $findReplace->search($this->book, new EditorSearchInput(find: 'one</p>\n<p>two|cat', regex: true, scope: EditorSearchScope::Current, path: self::A))['matches'];
        $this->assertSame([[1, 4], [2, 8], [3, 7]], array_map(static fn (array $row): array => [$row['line'], $row['column']], $rows));
    }

    public function testReplaceWritesThroughTheEditorWithTheGroups(): void
    {
        $this->createBook();
        [$editor, $findReplace] = $this->open();
        $search = new EditorSearchInput(find: '<p>(\w+) (cat)</p>', replace: '<p>$2 \1</p>', regex: true);
        $result = $findReplace->search($this->book, $search);
        $this->assertSame([self::A], array_column($result['files'], 'path'));

        $change = $findReplace->replace($this->book, $search, $this->replaceFiles($result));

        $content = "<p>one</p>\n<p>cat two</p>\n<p>\u{1F600} cat</p>\n";
        $this->assertSame($content, file_get_contents($this->contentPath(self::A)));
        $this->assertSame(['replaced' => 1, 'files' => [['path' => self::A, 'replaced' => 1]]], $change['result']);
        $this->assertSame([['path' => self::A, 'etag' => sha1($content)]], $change['changed']);
        $this->assertTrue($change['state']['dirty']);
        $this->assertSame(1, $change['state']['modified_count']);
        $this->assertSame(['recreate'], $this->published);
        $this->assertSame($content, $editor->readFile($this->book, self::A)['content']);
    }

    public function testReplaceKeepsTheByteOrderMarkAndWindowsLineBreaks(): void
    {
        $this->createBook();
        [, $findReplace] = $this->open();
        $search = new EditorSearchInput(find: '</p>\n<p>dog', replace: "</p>\n<p>big\\ndog", regex: true, scope: EditorSearchScope::Current, path: self::CRLF);

        $findReplace->replace($this->book, $search, $this->replaceFiles($findReplace->search($this->book, $search)));

        $this->assertSame("\u{FEFF}<p>cat</p>\r\n<p>big\r\ndog</p>\r\n", file_get_contents($this->contentPath(self::CRLF)));
    }

    public function testUntickedMatchesAreKept(): void
    {
        $this->createBook();
        [, $findReplace] = $this->open();
        $search = new EditorSearchInput(find: 'cat', replace: 'dog', scope: EditorSearchScope::Current, path: self::B);
        $result = $findReplace->search($this->book, $search);

        $change = $findReplace->replace($this->book, $search, [new EditorReplaceFileInput(self::B, $result['files'][0]['etag'], skip: [1])]);

        $this->assertSame("<p>The dog sat.</p>\n<p>A CAT and a dog.</p>\n", file_get_contents($this->contentPath(self::B)));
        $this->assertSame(2, $change['result']['replaced']);
    }

    public function testAReplaceThatChangesNothingWritesNothing(): void
    {
        $this->createBook();
        [, $findReplace] = $this->open();
        $search = new EditorSearchInput(find: 'cat', replace: 'cat', caseSensitive: true);
        $result = $findReplace->search($this->book, $search);

        $change = $findReplace->replace($this->book, $search, $this->replaceFiles($result));

        $this->assertSame(5, $change['result']['replaced']);
        $this->assertSame([], $change['changed']);
        $this->assertFalse($this->session->isDirty());
        $this->assertSame([], $this->published);
    }

    public function testAFileChangedSinceTheSearchIsAConflictAndNothingIsWritten(): void
    {
        $this->createBook();
        [$editor, $findReplace] = $this->open();
        $search = new EditorSearchInput(find: 'cat', replace: 'dog');
        $result = $findReplace->search($this->book, $search);
        $before = file_get_contents($this->contentPath(self::B));
        // Typed in a tab after the search (the page writes its tabs before a Replace)
        $editor->writeFile($this->book, self::A, "<p>a cat</p>\n", (string) sha1_file($this->contentPath(self::A)));

        try {
            $findReplace->replace($this->book, $search, $this->replaceFiles($result));
            $this->fail('A file changed since the search was replaced.');
        } catch (EditorConflictException $e) {
            $this->assertSame(EditorConflictException::REASON_ETAG, $e->getReason());
            $this->assertStringContainsString(self::A, $e->getMessage());
        }
        $this->assertSame($before, file_get_contents($this->contentPath(self::B)), 'the other files are not written either');
        $this->assertSame("<p>a cat</p>\n", file_get_contents($this->contentPath(self::A)));
    }

    public function testAFileThatLeftTheBookIsAConflictToo(): void
    {
        $this->createBook();
        [, $findReplace] = $this->open();

        $this->expectException(EditorConflictException::class);
        $findReplace->replace($this->book, new EditorSearchInput(find: 'cat'), [new EditorReplaceFileInput('OEBPS/Text/gone.xhtml', sha1('x'))]);
    }

    public function testAPatternThatDoesNotCompileIsRefusedBeforeAnyFileIsRead(): void
    {
        $this->createBook();
        [, $findReplace] = $this->open();

        try {
            $findReplace->search($this->book, new EditorSearchInput(find: '<p class="(', regex: true));
            $this->fail('The pattern compiled.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('missing closing parenthesis', $e->getMessage());
        }
        $this->expectException(EditorException::class);
        $findReplace->replace($this->book, new EditorSearchInput(find: '[a', regex: true), [new EditorReplaceFileInput(self::A, sha1('x'))]);
    }

    public function testAFilePcreStopsOnIsReportedAndNeverWritten(): void
    {
        $this->createBook([self::B => '<p>' . str_repeat('x', 40) . '!y</p> <p>xy</p>' . "\n"]);
        [, $findReplace] = $this->open();
        $search = new EditorSearchInput(find: '(x+x+)+y', replace: 'z', regex: true);

        $result = $findReplace->search($this->book, $search);

        $this->assertSame([], $result['matches'], 'no row of the file PCRE stopped on');
        $this->assertSame(0, $result['total']);
        $this->assertSame([self::B, self::LATIN1], array_column($result['skipped'], 'path'));
        $this->assertSame('error', $result['skipped'][0]['reason']);
        $this->assertStringContainsString('limit', $result['skipped'][0]['message']);
        $this->assertSame(2, $result['searched'], 'the other files are searched');

        $before = file_get_contents($this->contentPath(self::B));
        try {
            $findReplace->replace($this->book, $search, [new EditorReplaceFileInput(self::B, sha1($before))]);
            $this->fail('A file PCRE stopped on was replaced.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('Nothing was replaced', $e->getMessage());
        }
        $this->assertSame($before, file_get_contents($this->contentPath(self::B)));
        $this->assertFalse($this->session->isDirty());
    }

    public function testAFileThatIsNotUtf8CannotBeReplaced(): void
    {
        $this->createBook();
        [, $findReplace] = $this->open();
        $before = file_get_contents($this->contentPath(self::LATIN1));

        try {
            $findReplace->replace($this->book, new EditorSearchInput(find: 'cat', replace: 'dog'), [new EditorReplaceFileInput(self::LATIN1, sha1($before))]);
            $this->fail('A Latin-1 file was replaced.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('not UTF-8', $e->getMessage());
        }
        $this->assertSame($before, file_get_contents($this->contentPath(self::LATIN1)));
    }

    public function testAFileThatCannotBeReplacedStopsTheWholeReplace(): void
    {
        $this->createBook();
        [, $findReplace] = $this->open();
        $a = (string) file_get_contents($this->contentPath(self::A));
        $latin1 = (string) file_get_contents($this->contentPath(self::LATIN1));

        try {
            // The good file first: it must not be written before the bad one is seen
            $findReplace->replace($this->book, new EditorSearchInput(find: 'cat', replace: 'dog'), [
                new EditorReplaceFileInput(self::A, sha1($a)),
                new EditorReplaceFileInput(self::LATIN1, sha1($latin1)),
            ]);
            $this->fail('A Latin-1 file was replaced.');
        } catch (EditorException) {
        }
        $this->assertSame($a, file_get_contents($this->contentPath(self::A)));
        $this->assertFalse($this->session->isDirty());
        $this->assertSame([], $this->published);
    }

    public function testTheScopesWithoutAPackageThatParses(): void
    {
        $this->createBook();
        [, $findReplace] = $this->open();
        file_put_contents($this->contentPath(self::OPF), '<package>cat, broken');
        $paths = fn (EditorSearchScope $scope): array => array_column(
            $findReplace->search($this->book, new EditorSearchInput(find: 'cat', scope: $scope))['files'],
            'path',
        );

        $this->assertSame([self::OPF], $paths(EditorSearchScope::Opf), 'found by its extension');
        $this->assertSame([self::NCX], $paths(EditorSearchScope::Ncx));
        $this->assertSame([self::A, self::B, self::CRLF], $paths(EditorSearchScope::Html), 'without a spine, in zip order');
    }

    public function testAFileTooLargeForTheEditorIsSkipped(): void
    {
        $this->createBook();
        [, $findReplace] = $this->open();
        file_put_contents($this->contentPath(self::STYLE), str_repeat('cat ', EpubArchive::MAX_TEXT_BYTES / 4 + 1));

        $result = $findReplace->search($this->book, new EditorSearchInput(find: 'cat', scope: EditorSearchScope::Css));

        $this->assertSame(0, $result['total']);
        $this->assertSame([['path' => self::STYLE, 'reason' => 'too_large']], array_map(
            static fn (array $skipped): array => ['path' => $skipped['path'], 'reason' => $skipped['reason']],
            $result['skipped'],
        ));
    }

    public function testTheRowsAreCappedButEveryMatchIsCountedAndReplaced(): void
    {
        $count = BookFindReplace::MAX_ROWS + 500;
        $this->createBook([self::A => str_repeat("<p>cat</p>\n", $count)]);
        [, $findReplace] = $this->open();
        $search = new EditorSearchInput(find: 'cat', replace: 'dog', scope: EditorSearchScope::Current, path: self::A);

        $result = $findReplace->search($this->book, $search);

        $this->assertCount(BookFindReplace::MAX_ROWS, $result['matches']);
        $this->assertSame($count, $result['total']);
        $this->assertTrue($result['capped']);
        $this->assertSame($count, $result['files'][0]['count']);
        $last = $result['matches'][BookFindReplace::MAX_ROWS - 1];
        $this->assertSame([BookFindReplace::MAX_ROWS - 1, BookFindReplace::MAX_ROWS, 4], [$last['index'], $last['line'], $last['column']]);

        $change = $findReplace->replace($this->book, $search, $this->replaceFiles($result));

        $this->assertSame($count, $change['result']['replaced']);
        $this->assertSame(str_repeat("<p>dog</p>\n", $count), file_get_contents($this->contentPath(self::A)));
    }

    public function testTheTextAroundAMatchIsCutOnWholeCharacters(): void
    {
        $this->createBook([self::A => '<p>' . str_repeat('é', 100) . 'cat' . str_repeat('日', 100) . "</p>\n"]);
        [, $findReplace] = $this->open();

        $row = $findReplace->search($this->book, new EditorSearchInput(find: 'cat', scope: EditorSearchScope::Current, path: self::A))['matches'][0];

        $this->assertSame(str_repeat('é', BookFindReplace::CONTEXT_CHARS), $row['before']);
        $this->assertSame(str_repeat('日', BookFindReplace::CONTEXT_CHARS), $row['after']);
        $this->assertSame(104, $row['column']);
    }

    public function testALongMatchIsShortened(): void
    {
        $this->createBook([self::A => '<p>' . str_repeat('a', 500) . "</p>\n"]);
        [, $findReplace] = $this->open();

        $row = $findReplace->search($this->book, new EditorSearchInput(find: 'a+', replace: '[$0]', regex: true, scope: EditorSearchScope::Current, path: self::A))['matches'][0];

        $this->assertSame(str_repeat('a', BookFindReplace::MAX_SHOWN_CHARS) . '…', $row['match']);
        $this->assertSame('[' . str_repeat('a', BookFindReplace::MAX_SHOWN_CHARS - 1) . '…', $row['replacement']);
    }

    /**
     * The files of a dry run as the page sends them back for "Replace all".
     *
     * @return list<EditorReplaceFileInput>
     */
    private function replaceFiles(array $result): array
    {
        return array_map(static fn (array $file): EditorReplaceFileInput => new EditorReplaceFileInput($file['path'], $file['etag']), $result['files']);
    }

    private function contentPath(string $name): string
    {
        return $this->workspace->getContentDir(self::BOOK_ID) . '/' . $name;
    }

    /**
     * The editor with the book open, and find and replace on it.
     *
     * @return array{BookEditor, BookFindReplace}
     */
    private function open(): array
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            if ($entity instanceof BookEditSession) {
                $this->session = $entity;
            }
        });
        $sessions = $this->createStub(BookEditSessionRepository::class);
        $sessions->method('findForBook')->willReturnCallback(fn (): ?BookEditSession => $this->session);
        $sessions->method('markDirty')->willReturnCallback(function (): void {
            $this->session?->setDirty(true);
        });
        $sessions->method('countWithoutAnchor')->willReturn(['bookmarks' => 0, 'notes' => 0, 'positions' => 0]);
        $publisher = $this->createStub(BookUpdatePublisher::class);
        $publisher->method('publish')->willReturnCallback(function (Book $book, string $action): void {
            $this->published[] = substr($action, strlen('book:'));
        });

        $treeBuilder = new EpubTreeBuilder();
        $editor = new BookEditor(
            $entityManager,
            $sessions,
            new BookFileLocator(),
            $this->workspace,
            new EpubPacker(),
            new EpubPackageReader(),
            $treeBuilder,
            new BookMetadataUpdater(new EpubMetadataExtractor(new EpubPackageReader()), new BookFileLocator(), $this->createStub(CacheManager::class)),
            $publisher,
            $this->createStub(CoverWarmup::class),
            new LockFactory(new InMemoryStore()),
        );
        $editor->open($this->book, new User());

        return [$editor, new BookFindReplace($editor, $treeBuilder)];
    }
}
