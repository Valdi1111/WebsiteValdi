<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookEditSession;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\EditorConflictException;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Model\Epub\EpubEncryption;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Repository\BookEditSessionRepository;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\CoverWarmup;
use App\BooksBundle\Service\Editor\BookEditor;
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
 * The editor of a book from open to Save, on a temporary library with the real workspace, packer, package reader
 * and metadata updater; the database is replaced by an in-memory session:
 * - open extracts once and takes the session up again, sets right a session or a folder left alone, refuses DRM;
 * - files are read with their ETag, and written only when the ETag still matches and the file is text;
 * - Save rebuilds the .epub, keeps the .bak of the first Save only, reads the metadata again, tells Mercure, and
 *   refuses a file changed on disk (unless overwrite) or a broken package, leaving the book untouched;
 * - Discard and Close remove the working copy, Close only when there is nothing to save.
 */
class BookEditorTest extends TestCase
{
    private const int BOOK_ID = 5;

    private EpubFixture $fixture;
    private Book $book;
    private User $user;
    private string $epub;
    private EpubWorkspace $workspace;

    private ?BookEditSession $session = null;
    private int $flushes = 0;
    /** @var list<string> */
    private array $published = [];
    private bool $hubFails = false;
    /** How many times the worker was asked for the cover */
    private int $coverRuns = 0;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->epub = EditorBook::create($this->fixture);
        $library = (new Library())->setName('Test')->setBasePath($this->fixture->path('library'));
        (new \ReflectionProperty(Library::class, 'id'))->setValue($library, 3);
        $this->book = (new Book())->setUrl('/Series/Book.epub')->setLibrary($library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($this->book, self::BOOK_ID);
        $this->user = new User();
        $this->workspace = new EpubWorkspace($this->fixture->path('share'));
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testOpenExtractsTheBookAndAnswersItsState(): void
    {
        $state = $this->editor()->open($this->book, $this->user);

        $this->assertTrue($this->workspace->exists(self::BOOK_ID));
        $this->assertInstanceOf(BookEditSession::class, $this->session);
        $this->assertSame(EpubWorkspace::fingerprint($this->epub), $this->session->getSourceFingerprint());
        $this->assertSame(self::BOOK_ID, $state['book_id']);
        $this->assertFalse($state['dirty']);
        $this->assertFalse($state['source_changed']);
        $this->assertSame(0, $state['modified_count']);
        $this->assertSame(EditorBook::OPF_PATH, $state['opf_path']);
        $this->assertSame('3.0', $state['version']);
        $this->assertNull($state['package_error']);
        $this->assertSame(EditorBook::CHAPTER_2, $state['files'][0]['path']);
        $this->assertSame(['bookmarks' => 1, 'notes' => 2, 'positions' => 0], $state['without_anchor']);
    }

    public function testOpenAgainTakesTheSessionUp(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $session = $this->session;
        file_put_contents($this->workspace->getContentDir(self::BOOK_ID) . '/' . EditorBook::STYLE, 'changed');

        $state = $editor->open($this->book, $this->user);

        $this->assertSame($session, $this->session);
        $this->assertSame(1, $state['modified_count']);
    }

    public function testASessionWithoutItsFolderStartsAgainFromTheFile(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $old = $this->session;
        $this->workspace->remove(self::BOOK_ID);

        $editor->open($this->book, $this->user);

        $this->assertNotSame($old, $this->session);
        $this->assertTrue($this->workspace->exists(self::BOOK_ID));
    }

    public function testAFolderWithoutItsSessionIsReplaced(): void
    {
        $this->workspace->extract($this->epub, self::BOOK_ID);
        file_put_contents($this->workspace->getContentDir(self::BOOK_ID) . '/' . EditorBook::STYLE, 'left over');

        $state = $this->editor()->open($this->book, $this->user);

        $this->assertSame(0, $state['modified_count']);
    }

    public function testABookWithDrmIsNotOpened(): void
    {
        $encryption = '<encryption xmlns="urn:oasis:names:tc:opendocument:xmlns:container" xmlns:enc="http://www.w3.org/2001/04/xmlenc#">'
            . '<enc:EncryptedData><enc:EncryptionMethod Algorithm="http://www.w3.org/2001/04/xmlenc#aes128-cbc"/>'
            . '<enc:CipherData><enc:CipherReference URI="OEBPS/Text/chapter1.xhtml"/></enc:CipherData></enc:EncryptedData></encryption>';
        $this->fixture->create(EditorBook::opf(), EditorBook::entries() + [EpubEncryption::PATH => $encryption], 'library/Series/Book.epub', EditorBook::OPF_PATH);

        try {
            $this->editor()->open($this->book, $this->user);
            $this->fail('A book with DRM was opened.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('DRM', $e->getMessage());
        }
        $this->assertNull($this->session);
        $this->assertFalse($this->workspace->exists(self::BOOK_ID));
    }

    public function testWithoutASessionNothingCanBeReadOrSaved(): void
    {
        $this->expectException(EditorNotFoundException::class);

        $this->editor()->readFile($this->book, EditorBook::STYLE);
    }

    public function testAFileIsReadWithItsMediaTypeAndEtag(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        // The name as a macOS href would give it (decomposed "ü")
        $file = $editor->readFile($this->book, "OEBPS/Text/Chapter u\u{0308} 3.xhtml");

        $this->assertSame(EditorBook::CHAPTER_3, $file['path']);
        $this->assertSame(EditorBook::chapter('Chapter three'), $file['content']);
        $this->assertSame('application/xhtml+xml', $file['media_type']);
        $this->assertSame(sha1($file['content']), $file['etag']);
        $this->assertNull($file['obfuscation']);
        $this->assertSame('text/plain', $editor->readFile($this->book, EditorBook::EXTRA)['media_type']);
    }

    public function testThePreviewGetsObfuscatedFontsDeobfuscated(): void
    {
        $encryption = '<encryption xmlns="urn:oasis:names:tc:opendocument:xmlns:container" xmlns:enc="http://www.w3.org/2001/04/xmlenc#">'
            . '<enc:EncryptedData><enc:EncryptionMethod Algorithm="http://www.idpf.org/2008/embedding"/>'
            . '<enc:CipherData><enc:CipherReference URI="OEBPS/Fonts/serif.woff2"/></enc:CipherData></enc:EncryptedData></encryption>';
        $font = EditorBook::entries()[EditorBook::FONT];
        $key = sha1('urn:uuid:12345678-1234-1234-1234-123456789abc', true);
        $obfuscated = $font;
        for ($i = 0; $i < min(1040, strlen($font)); $i++) {
            $obfuscated[$i] = $font[$i] ^ $key[$i % 20];
        }
        $this->fixture->create(EditorBook::opf(), [EditorBook::FONT => $obfuscated] + EditorBook::entries() + [EpubEncryption::PATH => $encryption], 'library/Series/Book.epub', EditorBook::OPF_PATH);
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $raw = $editor->readFile($this->book, EditorBook::FONT);
        $preview = $editor->readFile($this->book, EditorBook::FONT, deobfuscate: true);

        $this->assertSame($obfuscated, $raw['content'], 'the editor and foliate get the font as it is');
        $this->assertSame($font, $preview['content']);
        $this->assertSame(EpubEncryption::IDPF_FONT_OBFUSCATION, $preview['obfuscation']);
        $this->assertSame(sha1($font), $preview['etag']);
        $this->assertSame(EditorBook::chapter('Chapter one'), $editor->readFile($this->book, EditorBook::CHAPTER_1, deobfuscate: true)['content']);
    }

    public function testAnUnknownFileIsNotFound(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $this->expectException(EditorNotFoundException::class);
        $editor->readFile($this->book, '../../../../etc/passwd');
    }

    public function testAWriteWithTheRightEtagReplacesTheFileAndMarksTheSession(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $etag = $editor->readFile($this->book, EditorBook::STYLE)['etag'];

        $newEtag = $editor->writeFile($this->book, EditorBook::STYLE, 'p { color: red; }', $etag);

        $this->assertSame(sha1('p { color: red; }'), $newEtag);
        $this->assertSame('p { color: red; }', $editor->readFile($this->book, EditorBook::STYLE)['content']);
        $this->assertTrue($this->session->isDirty());
        $this->assertSame(['recreate'], $this->published, 'the library shows "unsaved changes"');

        $editor->writeFile($this->book, EditorBook::STYLE, 'p { color: blue; }', $newEtag);
        $this->assertSame(['recreate'], $this->published, 'once');
    }

    public function testAWriteWithAnOldEtagIsAConflict(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $etag = $editor->readFile($this->book, EditorBook::STYLE)['etag'];
        $editor->writeFile($this->book, EditorBook::STYLE, 'from another tab', $etag);

        try {
            $editor->writeFile($this->book, EditorBook::STYLE, 'from this tab', $etag);
            $this->fail('An old ETag was accepted.');
        } catch (EditorConflictException $e) {
            $this->assertSame(EditorConflictException::REASON_ETAG, $e->getReason());
        }
        $this->assertSame('from another tab', $editor->readFile($this->book, EditorBook::STYLE)['content']);
    }

    public function testOnlyTextFilesCanBeWritten(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $file = $editor->readFile($this->book, EditorBook::COVER);

        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('not a text file');
        $editor->writeFile($this->book, EditorBook::COVER, 'text', $file['etag']);
    }

    public function testMimetypeCannotBeWritten(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $file = $editor->readFile($this->book, 'mimetype');

        $this->expectException(EditorException::class);
        $editor->writeFile($this->book, 'mimetype', 'text/plain', $file['etag']);
    }

    public function testSaveRebuildsTheBookKeepsTheFirstBackupAndReadsTheMetadataAgain(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $original = file_get_contents($this->epub);
        $opf = $editor->readFile($this->book, EditorBook::OPF_PATH);
        $editor->writeFile($this->book, EditorBook::OPF_PATH, EditorBook::opf('Edited title'), $opf['etag']);
        $this->published = [];

        $result = $editor->save($this->book, false);

        $this->assertSame([], $result['warnings']);
        $this->assertTrue($result['saved']);
        $this->assertSame($original, file_get_contents($this->epub . '.bak'));
        $zip = new \ZipArchive();
        $zip->open($this->epub, \ZipArchive::RDONLY);
        $this->assertSame(EditorBook::opf('Edited title'), $zip->getFromName(EditorBook::OPF_PATH));
        $zip->close();
        $this->assertSame('Edited title', $this->book->getBookMetadata()->getTitle());
        $this->assertFalse($this->session->isDirty());
        $this->assertNotNull($this->session->getLastSaved());
        $this->assertSame(EpubWorkspace::fingerprint($this->epub), $this->session->getSourceFingerprint());
        $this->assertSame(0, $result['state']['modified_count']);
        $this->assertFalse($result['state']['source_changed']);
        $this->assertSame(['recreate'], $this->published);
        $this->assertSame(1, $this->coverRuns);

        // A second Save of the session keeps the .bak of the book as it was before the session
        $opf = $editor->readFile($this->book, EditorBook::OPF_PATH);
        $editor->writeFile($this->book, EditorBook::OPF_PATH, EditorBook::opf('Second title'), $opf['etag']);
        $editor->save($this->book, false);
        $this->assertSame($original, file_get_contents($this->epub . '.bak'));
        $this->assertSame('Second title', $this->book->getBookMetadata()->getTitle());
    }

    public function testAFileChangedOnDiskIsAConflictUnlessOverwritten(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        EditorBook::create($this->fixture, title: 'Replaced by hand');
        touch($this->epub, time() + 10);

        try {
            $editor->save($this->book, false);
            $this->fail('A file changed on disk was overwritten.');
        } catch (EditorConflictException $e) {
            $this->assertSame(EditorConflictException::REASON_SOURCE, $e->getReason());
        }
        $this->assertTrue($editor->getState($this->book)['source_changed']);

        $replaced = file_get_contents($this->epub);
        $editor->save($this->book, true);

        $this->assertSame('Original title', $this->book->getBookMetadata()->getTitle());
        $this->assertFalse($editor->getState($this->book)['source_changed']);
        $this->assertSame($replaced, file_get_contents($this->epub . '.bak'), 'the version replaced on disk is kept');
    }

    public function testASaveWithNothingChangedWritesNothing(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $before = file_get_contents($this->epub);

        $result = $editor->save($this->book, false);

        $this->assertSame(['Nothing to save: the .epub already has every change.'], $result['warnings']);
        $this->assertFalse($result['saved']);
        $this->assertSame($before, file_get_contents($this->epub));
        $this->assertFileDoesNotExist($this->epub . '.bak');
        $this->assertNull($this->session->getLastSaved());
        $this->assertSame([], $this->published);
        $this->assertSame(0, $this->coverRuns);
    }

    public function testABrokenPackageIsNotSavedAndTheBookIsUntouched(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $before = file_get_contents($this->epub);
        $opf = $editor->readFile($this->book, EditorBook::OPF_PATH);
        $editor->writeFile($this->book, EditorBook::OPF_PATH, '<package', $opf['etag']);

        $this->assertNotNull($editor->getState($this->book)['package_error']);
        try {
            $editor->save($this->book, false);
            $this->fail('A broken package was saved.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('package is broken', $e->getMessage());
        }
        $this->assertSame($before, file_get_contents($this->epub));
        $this->assertFileDoesNotExist($this->epub . '.bak');
        $this->assertTrue($this->session->isDirty());
    }

    public function testAHubThatFailsDoesNotFailTheSave(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $etag = $editor->readFile($this->book, EditorBook::STYLE)['etag'];
        $editor->writeFile($this->book, EditorBook::STYLE, 'changed', $etag);
        $this->hubFails = true;

        $result = $editor->save($this->book, false);

        $this->assertSame([], $result['warnings']);
        $this->assertNotNull($this->session->getLastSaved());
    }

    public function testDiscardRemovesTheWorkingCopyAndTheSession(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $etag = $editor->readFile($this->book, EditorBook::STYLE)['etag'];
        $editor->writeFile($this->book, EditorBook::STYLE, 'changed', $etag);
        $this->published = [];

        $editor->discard($this->book);

        $this->assertNull($this->session);
        $this->assertFalse($this->workspace->exists(self::BOOK_ID));
        $this->assertSame(['recreate'], $this->published, 'the "unsaved changes" sign goes away');
        $this->assertFileDoesNotExist($this->epub . '.bak');
    }

    public function testCloseRemovesOnlyASessionWithNothingToSave(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $etag = $editor->readFile($this->book, EditorBook::STYLE)['etag'];
        $editor->writeFile($this->book, EditorBook::STYLE, 'changed', $etag);

        $this->assertFalse($editor->close($this->book));
        $this->assertTrue($this->workspace->exists(self::BOOK_ID));

        $editor->save($this->book, false);
        $this->assertTrue($editor->close($this->book));
        $this->assertNull($this->session);
        $this->assertFalse($this->workspace->exists(self::BOOK_ID));
    }

    public function testAChangeWrittenBackToTheOriginalIsNothingToSave(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $file = $editor->readFile($this->book, EditorBook::STYLE);
        $etag = $editor->writeFile($this->book, EditorBook::STYLE, 'changed', $file['etag']);
        $editor->writeFile($this->book, EditorBook::STYLE, $file['content'], $etag);

        $this->published = [];
        $state = $editor->getState($this->book);

        $this->assertSame(0, $state['modified_count']);
        $this->assertFalse($state['dirty']);
        $this->assertFalse($this->session->isDirty());
        $this->assertSame(['recreate'], $this->published, 'the "unsaved changes" sign goes away');
    }

    public function testCloseRemovesASessionWhoseChangesWereWrittenBack(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $file = $editor->readFile($this->book, EditorBook::STYLE);
        $etag = $editor->writeFile($this->book, EditorBook::STYLE, 'changed', $file['etag']);
        $editor->writeFile($this->book, EditorBook::STYLE, $file['content'], $etag);
        $this->assertTrue($this->session->isDirty());

        $this->assertTrue($editor->close($this->book));
        $this->assertNull($this->session);
    }

    public function testAChangeOnTheServerReportsTheFilesItWroteAndMarksTheSession(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $change = $editor->change($this->book, 'test', function (EpubWorkingCopy $copy, ?EpubPackage $package): string {
            $this->assertNotNull($package);
            $copy->write(EditorBook::STYLE, 'p { margin: 0; }');
            $copy->write(EditorBook::CHAPTER_1, '<html/>');

            return 'done';
        });

        $this->assertSame('done', $change['result']);
        $this->assertSame([
            ['path' => EditorBook::STYLE, 'etag' => sha1('p { margin: 0; }')],
            ['path' => EditorBook::CHAPTER_1, 'etag' => sha1('<html/>')],
        ], $change['changed']);
        $this->assertTrue($change['state']['dirty']);
        $this->assertSame(2, $change['state']['modified_count']);
        $this->assertSame(['recreate'], $this->published, 'the library shows "unsaved changes"');
        $this->assertSame('p { margin: 0; }', $editor->readFile($this->book, EditorBook::STYLE)['content']);
    }

    public function testAChangeThatWritesNothingLeavesTheSessionAsItWas(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $change = $editor->change($this->book, 'test', fn (): array => ['matches' => 0]);

        $this->assertSame(['matches' => 0], $change['result']);
        $this->assertSame([], $change['changed']);
        $this->assertFalse($this->session->isDirty());
        $this->assertSame([], $this->published);
    }

    public function testInspectReadsTheWorkingCopyWithoutChangingIt(): void
    {
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $names = $editor->inspect($this->book, fn (EpubWorkingCopy $copy, ?EpubPackage $package): array => array_values(array_filter(
            array_column($copy->getEntries(), 'name'),
            fn (string $name): bool => EpubTreeBuilder::isTextEntry($name, $package),
        )));

        $this->assertContains(EditorBook::CHAPTER_1, $names);
        $this->assertContains(EditorBook::OPF_PATH, $names);
        $this->assertNotContains(EditorBook::COVER, $names);
        $this->assertNotContains('mimetype', $names);
        $this->assertFalse($this->session->isDirty());
    }

    public function testAChangeOrAnInspectionNeedsASession(): void
    {
        $editor = $this->editor();

        try {
            $editor->change($this->book, 'test', fn (): null => null);
            $this->fail('A change without a session was run.');
        } catch (EditorNotFoundException) {
        }
        $this->expectException(EditorNotFoundException::class);
        $editor->inspect($this->book, fn (): null => null);
    }

    private function editor(): BookEditor
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            if ($entity instanceof BookEditSession) {
                $this->session = $entity;
            }
        });
        $entityManager->method('remove')->willReturnCallback(function (object $entity): void {
            if ($entity === $this->session) {
                $this->session = null;
            }
        });
        $entityManager->method('flush')->willReturnCallback(function (): void {
            ++$this->flushes;
        });

        $sessions = $this->createStub(BookEditSessionRepository::class);
        $sessions->method('findForBook')->willReturnCallback(fn (): ?BookEditSession => $this->session);
        $sessions->method('markDirty')->willReturnCallback(function (): void {
            $this->session?->setDirty(true);
        });
        $sessions->method('countWithoutAnchor')->willReturn(['bookmarks' => 1, 'notes' => 2, 'positions' => 0]);

        $cacheManager = $this->createStub(CacheManager::class);
        $publisher = $this->createStub(BookUpdatePublisher::class);
        // The session is already dirty when the write publishes (markDirty runs first)
        $publisher->method('publish')->willReturnCallback(function (Book $book, string $action): void {
            if ($this->hubFails) {
                throw new \RuntimeException('The hub does not answer.');
            }
            $this->published[] = substr($action, strlen('book:'));
        });

        $covers = $this->createStub(CoverWarmup::class);
        $covers->method('start')->willReturnCallback(function (): void {
            ++$this->coverRuns;
        });

        return new BookEditor(
            $entityManager,
            $sessions,
            new BookFileLocator(),
            $this->workspace,
            new EpubPacker(),
            new EpubPackageReader(),
            new EpubTreeBuilder(),
            new BookMetadataUpdater(new EpubMetadataExtractor(new EpubPackageReader()), new BookFileLocator(), $cacheManager),
            $publisher,
            $covers,
            new LockFactory(new InMemoryStore()),
        );
    }
}
