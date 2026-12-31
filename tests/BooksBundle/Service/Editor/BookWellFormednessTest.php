<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookEditSession;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Model\Epub\EpubText;
use App\BooksBundle\Repository\BookEditSessionRepository;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\CoverWarmup;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\Editor\BookWellFormedness;
use App\BooksBundle\Service\Editor\EpubPacker;
use App\BooksBundle\Service\Editor\EpubTreeBuilder;
use App\BooksBundle\Service\Editor\EpubWorkspace;
use App\BooksBundle\Service\Editor\XhtmlMender;
use App\BooksBundle\Service\Editor\XmlWellFormednessChecker;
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
 * Well-formedness and Mend on a book open in the editor (README §6.9), with the real workspace, editor, checker and
 * mender on an EPUB 2 written for these tests (spine order differing from zip order, a chapter with a byte order
 * mark and CRLF line breaks, an XHTML 1.1 chapter using &nbsp;, a Latin-1 chapter, a broken NCX, a manifest item
 * without its file, a spine itemref without its item); the database is replaced by an in-memory session:
 * - the problems of the whole book in spine order, at the editor's line and column, the files not well-formed with
 *   their ETag and whether Mend can repair them, the skipped files, the package problems;
 * - Mend's preview writes nothing; Mend writes only the files still as previewed, keeps their byte order mark and
 *   line breaks, never touches a well-formed file, and marks the session as a change does.
 */
class BookWellFormednessTest extends TestCase
{
    private const int BOOK_ID = 8;
    private const string OPF = 'OEBPS/content.opf';
    private const string CH1 = 'OEBPS/Text/ch1.xhtml';
    private const string CH2 = 'OEBPS/Text/ch2.xhtml';
    private const string CH3 = 'OEBPS/Text/ch3.xhtml';
    private const string LATIN = 'OEBPS/Text/latin1.xhtml';
    private const string NCX = 'OEBPS/toc.ncx';
    private const string SVG = 'OEBPS/Images/map.svg';
    private const string CSS = 'OEBPS/Styles/style.css';

    /** Line 6 is not well-formed: "<br>" is closed by "</p>"; with a byte order mark and CRLF line breaks */
    private const string BROKEN_CHAPTER = "\u{FEFF}<?xml version=\"1.0\" encoding=\"utf-8\"?>\r\n"
        . "<!DOCTYPE html PUBLIC \"-//W3C//DTD XHTML 1.1//EN\" \"http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd\">\r\n"
        . "<html xmlns=\"http://www.w3.org/1999/xhtml\">\r\n"
        . "<head><title>Due</title></head>\r\n"
        . "<body>\r\n"
        . "<p>Perché 😀 <br>due</p>\r\n"
        . "<p>Tre&nbsp;quattro</p>\r\n"
        . "</body>\r\n"
        . "</html>\r\n";

    private EpubFixture $fixture;
    private Book $book;
    private EpubWorkspace $workspace;
    private ?BookEditSession $session = null;
    /** @var list<string> */
    private array $published = [];

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->fixture->create(self::opf(), self::entries(), 'library/Book.epub', self::OPF);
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

    public function testTheProblemsOfTheWholeBook(): void
    {
        [$editor, $wellFormedness] = $this->services();
        $editor->open($this->book, new User());

        $result = $wellFormedness->problems($this->book);

        // The spine first (ch2, ch1, ch3), then zip order; the Latin-1 chapter is skipped, the CSS is not XML
        $this->assertSame(7, $result['checked']);
        $this->assertSame([['path' => self::LATIN, 'reason' => 'Not UTF-8: the editor leaves it as it is.']], $result['skipped']);
        $this->assertSame([
            ['path' => self::CH2, 'etag' => sha1(self::BROKEN_CHAPTER), 'mendable' => true],
            ['path' => self::NCX, 'etag' => sha1(self::entries()[self::NCX]), 'mendable' => false],
        ], $result['not_well_formed']);

        $this->assertCount(4, $result['problems']);
        [$chapter, $ncx, $missing, $unknown] = $result['problems'];
        // "<p>Perché 😀 <br>due</p>": after "</p>", the emoji counting two UTF-16 units; the BOM and the CRLF count nothing
        $this->assertSame(['path' => self::CH2, 'line' => 6, 'column' => 25, 'severity' => 'error'], array_intersect_key($chapter, array_flip(['path', 'line', 'column', 'severity'])));
        $this->assertSame('XML', $chapter['source']);
        $this->assertStringContainsString('mismatch', $chapter['message']);
        $this->assertSame(self::NCX, $ncx['path']);
        $this->assertSame(['path' => self::OPF, 'line' => 9, 'column' => null, 'severity' => 'error', 'source' => 'package'], array_diff_key($missing, ['message' => true]));
        $this->assertStringContainsString('Text/missing.xhtml', $missing['message']);
        $this->assertSame(['path' => self::OPF, 'line' => 20, 'column' => null, 'severity' => 'error', 'source' => 'package'], array_diff_key($unknown, ['message' => true]));
        $this->assertStringContainsString('"ghost"', $unknown['message']);
    }

    public function testMendsPreviewWritesNothing(): void
    {
        [$editor, $wellFormedness] = $this->services();
        $editor->open($this->book, new User());

        $preview = $wellFormedness->mendPreview($this->book);

        $this->assertSame([], $preview['skipped'], 'the NCX is not XHTML; the well-formed files and the Latin-1 one have nothing to tell');
        $this->assertCount(1, $preview['files']);
        $file = $preview['files'][0];
        $this->assertSame(self::CH2, $file['path']);
        $this->assertSame(sha1(self::BROKEN_CHAPTER), $file['etag']);
        $this->assertSame(EpubText::decode(self::BROKEN_CHAPTER)->text, $file['original'], 'as the editor shows it');
        $this->assertStringNotContainsString("\r", $file['mended']);
        // Only the line Mend repairs changes: "&nbsp;" is kept under the XHTML 1.1 DOCTYPE
        $original = explode("\n", $file['original']);
        $mended = explode("\n", $file['mended']);
        $this->assertSame('<p>Perché 😀 <br/>due</p>', $mended[5]);
        $original[5] = $mended[5];
        $this->assertSame($original, $mended);
        $this->assertTrue((new XmlWellFormednessChecker())->check($file['mended'])['well_formed']);
        $this->assertSame(sha1(self::BROKEN_CHAPTER), sha1_file($this->pathOf(self::CH2)));
        $this->assertFalse($this->session->isDirty());
    }

    public function testMendsPreviewOfChosenFilesTellsWhyOthersAreLeft(): void
    {
        [$editor, $wellFormedness] = $this->services();
        $editor->open($this->book, new User());

        $preview = $wellFormedness->mendPreview($this->book, [self::CH1, self::NCX, self::CSS, self::LATIN, 'OEBPS/none.xhtml', 'oebps/text/CH2.xhtml']);

        $this->assertSame([self::CH2], array_column($preview['files'], 'path'), 'a name resolved as the editor does');
        $this->assertSame([
            ['path' => self::CH1, 'reason' => 'The file is well-formed: Mend leaves it as it is.'],
            ['path' => self::NCX, 'reason' => 'Mend repairs XHTML files only.'],
            ['path' => self::CSS, 'reason' => 'Mend repairs XHTML files only.'],
            ['path' => self::LATIN, 'reason' => 'Not UTF-8: the editor leaves it as it is.'],
            ['path' => 'OEBPS/none.xhtml', 'reason' => 'The book has no such file.'],
        ], $preview['skipped']);
    }

    public function testMendWritesTheFileWithItsBomAndLineBreaksAndNothingElse(): void
    {
        [$editor, $wellFormedness] = $this->services();
        $editor->open($this->book, new User());
        $before = $this->sha1s();
        $preview = $wellFormedness->mendPreview($this->book, [self::CH2])['files'][0];

        $change = $wellFormedness->mend($this->book, [
            ['path' => self::CH2, 'etag' => $preview['etag']],
            ['path' => self::CH1, 'etag' => $before[self::CH1]],
        ]);

        $bytes = (string) file_get_contents($this->pathOf(self::CH2));
        $this->assertStringStartsWith("\u{FEFF}<?xml version=\"1.0\" encoding=\"utf-8\"?>\r\n<!DOCTYPE html PUBLIC", $bytes, 'the byte order mark and the prolog kept');
        $this->assertSame(substr_count($bytes, "\n"), substr_count($bytes, "\r\n"), 'CRLF line breaks kept');
        $this->assertSame(EpubText::decode($bytes)->text, $preview['mended'], 'what the preview showed');
        $lines = explode("\r\n", self::BROKEN_CHAPTER);
        $lines[5] = '<p>Perché 😀 <br/>due</p>';
        $this->assertSame(implode("\r\n", $lines), $bytes, 'every other line byte for byte as it was');
        $this->assertSame([self::CH2], $change['result']['mended']);
        $this->assertSame([['path' => self::CH1, 'reason' => 'The file is well-formed: Mend leaves it as it is.']], $change['result']['skipped']);
        $this->assertSame([['path' => self::CH2, 'etag' => sha1($bytes)]], $change['changed']);
        $this->assertTrue($change['state']['dirty']);
        $this->assertSame(['recreate'], $this->published);
        $after = $this->sha1s();
        unset($before[self::CH2], $after[self::CH2]);
        $this->assertSame($before, $after, 'every other file byte for byte as it was');
        $this->assertSame([self::NCX], array_column($wellFormedness->problems($this->book)['not_well_formed'], 'path'), 'only the NCX is left');
    }

    public function testMendSkipsAFileChangedSinceThePreview(): void
    {
        [$editor, $wellFormedness] = $this->services();
        $editor->open($this->book, new User());
        $preview = $wellFormedness->mendPreview($this->book, [self::CH2])['files'][0];
        $changed = str_replace('Due', 'Two', self::BROKEN_CHAPTER);
        file_put_contents($this->pathOf(self::CH2), $changed);

        $change = $wellFormedness->mend($this->book, [['path' => self::CH2, 'etag' => $preview['etag']]]);

        $this->assertSame([], $change['result']['mended']);
        $this->assertSame([['path' => self::CH2, 'reason' => 'The file changed since Mend was previewed: preview it again.']], $change['result']['skipped']);
        $this->assertSame([], $change['changed']);
        $this->assertSame($changed, file_get_contents($this->pathOf(self::CH2)));
        $this->assertSame([], $this->published);
    }

    public function testAFileMendCannotRepairIsLeftAsItIs(): void
    {
        [$editor, $wellFormedness] = $this->services();
        $editor->open($this->book, new User());
        // A prefix nobody declares: HTML keeps the attribute as it is, so the result is still not well-formed
        $broken = '<html xmlns="http://www.w3.org/1999/xhtml"><body><p ibooks:x="y">x</body></html>';
        file_put_contents($this->pathOf(self::CH3), $broken);

        $preview = $wellFormedness->mendPreview($this->book, [self::CH3]);
        $change = $wellFormedness->mend($this->book, [['path' => self::CH3, 'etag' => sha1($broken)]]);

        $this->assertSame([], $preview['files']);
        $this->assertStringStartsWith('Mend cannot make it well-formed: ', $preview['skipped'][0]['reason']);
        $this->assertSame($preview['skipped'], $change['result']['skipped']);
        $this->assertSame($broken, file_get_contents($this->pathOf(self::CH3)));
    }

    public function testAFileWithPrefixedElementsIsNotMended(): void
    {
        [$editor, $wellFormedness] = $this->services();
        $editor->open($this->book, new User());
        $broken = '<html xmlns="http://www.w3.org/1999/xhtml"><body><p>x<br><svg:svg xmlns:svg="http://www.w3.org/2000/svg" viewBox="0 0 1 1"/></p></body></html>';
        file_put_contents($this->pathOf(self::CH3), $broken);

        $preview = $wellFormedness->mendPreview($this->book, [self::CH3]);

        $this->assertSame([], $preview['files']);
        $this->assertStringContainsString('namespace prefix', $preview['skipped'][0]['reason']);
    }

    public function testWithoutASessionThereIsNothingToCheck(): void
    {
        [, $wellFormedness] = $this->services();

        $this->expectException(EditorNotFoundException::class);
        $wellFormedness->problems($this->book);
    }

    private function pathOf(string $name): string
    {
        return $this->workspace->getContentDir(self::BOOK_ID) . '/' . $name;
    }

    /**
     * @return array<string, string> sha1 of every file of the working copy
     */
    private function sha1s(): array
    {
        $sha1s = [];
        foreach (['mimetype', 'META-INF/container.xml', self::OPF, ...array_keys(self::entries())] as $name) {
            $sha1s[$name] = (string) sha1_file($this->pathOf($name));
        }

        return $sha1s;
    }

    private static function opf(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <package xmlns="http://www.idpf.org/2007/opf" version="2.0" unique-identifier="uid">
              <metadata xmlns:dc="http://purl.org/dc/elements/1.1/">
                <dc:identifier id="uid">urn:uuid:12345678-1234-1234-1234-123456789abc</dc:identifier>
                <dc:title>Mend</dc:title>
                <dc:language>it</dc:language>
              </metadata>
              <manifest>
                <item id="missing" href="Text/missing.xhtml" media-type="application/xhtml+xml"/>
                <item id="ch1" href="Text/ch1.xhtml" media-type="application/xhtml+xml"/>
                <item id="ch2" href="Text/ch2.xhtml" media-type="application/xhtml+xml"/>
                <item id="ch3" href="Text/ch3.xhtml" media-type="application/xhtml+xml"/>
                <item id="latin" href="Text/latin1.xhtml" media-type="application/xhtml+xml"/>
                <item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>
                <item id="css" href="Styles/style.css" media-type="text/css"/>
                <item id="map" href="Images/map.svg" media-type="image/svg+xml"/>
                <item id="font" href="https://fonts.example.com/serif.woff2" media-type="font/woff2"/>
              </manifest>
              <spine toc="ncx">
                <itemref idref="ghost"/>
                <itemref idref="ch2"/>
                <itemref idref="ch1"/>
                <itemref idref="ch3"/>
                <itemref idref="latin"/>
              </spine>
            </package>
            XML;
    }

    /**
     * @return array<string, string>
     */
    private static function entries(): array
    {
        $chapter = static fn (string $text): string => "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n"
            . "<!DOCTYPE html PUBLIC \"-//W3C//DTD XHTML 1.1//EN\" \"http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd\">\n"
            . "<html xmlns=\"http://www.w3.org/1999/xhtml\"><head><title>{$text}</title></head><body><p>{$text}</p></body></html>\n";

        return [
            self::CH1 => $chapter('Uno&nbsp;&mdash; perché'),
            self::CH3 => $chapter('Tre'),
            self::CH2 => self::BROKEN_CHAPTER,
            self::LATIN => $chapter("caf\xE9"),
            self::NCX => '<?xml version="1.0" encoding="UTF-8"?><ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1"><navMap><navPoint id="n1"></navMap></ncx>',
            self::CSS => "p { margin: 0; }\n",
            self::SVG => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>',
        ];
    }

    /**
     * @return array{BookEditor, BookWellFormedness}
     */
    private function services(): array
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

        $editor = new BookEditor(
            $entityManager,
            $sessions,
            new BookFileLocator(),
            $this->workspace,
            new EpubPacker(),
            new EpubPackageReader(),
            new EpubTreeBuilder(),
            new BookMetadataUpdater(new EpubMetadataExtractor(new EpubPackageReader()), new BookFileLocator(), $this->createStub(CacheManager::class)),
            $publisher,
            $this->createStub(CoverWarmup::class),
            new LockFactory(new InMemoryStore()),
        );
        $checker = new XmlWellFormednessChecker();

        return [$editor, new BookWellFormedness($editor, $checker, new XhtmlMender($checker))];
    }
}
