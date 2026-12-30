<?php

namespace App\Tests\BooksBundle\Service\Editor\EpubCheck;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookEditSession;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubCheckException;
use App\BooksBundle\Exception\EpubCheckTimeoutException;
use App\BooksBundle\Exception\EpubCheckUnavailableException;
use App\BooksBundle\Message\RunEpubCheckMessage;
use App\BooksBundle\MessageHandler\RunEpubCheckMessageHandler;
use App\BooksBundle\Model\EpubCheck\EpubCheckReport;
use App\BooksBundle\Repository\BookEditSessionRepository;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\CoverWarmup;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\Editor\EpubCheck\BookEpubChecker;
use App\BooksBundle\Service\Editor\EpubCheck\EpubCheckJobStore;
use App\BooksBundle\Service\Editor\EpubCheck\EpubCheckProblemMapper;
use App\BooksBundle\Service\Editor\EpubPacker;
use App\BooksBundle\Service\Editor\EpubTreeBuilder;
use App\BooksBundle\Service\Editor\EpubWorkspace;
use App\BooksBundle\Service\Epub\EpubMetadataExtractor;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\Tests\BooksBundle\Epub\EpubFixture;
use App\Tests\BooksBundle\Model\EpubCheck\EpubCheckReportTest;
use App\Tests\BooksBundle\Service\Editor\EditorBook;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * EPUBCheck as a job of the editor, from the start in the web request to the worker's handler, on a temporary
 * library with the real editor, workspace and packer; EPUBCheck is a fake, the database an in-memory session and the
 * queue a list:
 * - a start queues one run (a second start gets it), refused without a session or without EPUBCheck; a run left
 *   queued or running too long is stale and replaced;
 * - the handler checks the working copy packed as Save writes it, and stores the problems, or the reason of a
 *   failure (EPUBCheck's error, the time limit, anything else);
 * - a replaced run, a message handled twice, a book gone, a working copy discarded meanwhile leave nothing behind;
 * - the status tells whether the files changed since they were checked.
 */
class BookEpubCheckerTest extends TestCase
{
    private const int BOOK_ID = 5;

    private EpubFixture $fixture;
    private Book $book;
    private EpubWorkspace $workspace;
    private FakeEpubCheckRunner $runner;
    private MockClock $clock;
    private InMemoryStore $locks;
    private BookEditor $editor;
    private BookEpubChecker $checker;

    private ?BookEditSession $session = null;
    private bool $bookExists = true;
    private ?\Throwable $busFailure = null;
    /** @var list<RunEpubCheckMessage> */
    private array $dispatched = [];
    /** @var list<array{string, string}> level and message of each log record */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        EditorBook::create($this->fixture);
        $library = (new Library())->setName('Test')->setBasePath($this->fixture->path('library'));
        (new \ReflectionProperty(Library::class, 'id'))->setValue($library, 3);
        $this->book = (new Book())->setUrl('/Series/Book.epub')->setLibrary($library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($this->book, self::BOOK_ID);
        $this->workspace = new EpubWorkspace($this->fixture->path('share'));
        $this->runner = new FakeEpubCheckRunner();
        $this->clock = new MockClock('2026-12-12 21:00:00', 'Europe/Rome');
        $this->locks = new InMemoryStore();
        $this->editor = $this->editor();
        $this->checker = $this->checker();
        $this->editor->open($this->book, null);
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testNothingRunsOnABookThatIsNotOpenInTheEditor(): void
    {
        $this->editor->discard($this->book);

        try {
            $this->checker->start($this->book);
            $this->fail('A run started without a working copy.');
        } catch (EditorNotFoundException) {
        }
        $this->expectException(EditorNotFoundException::class);
        $this->checker->status($this->book);
    }

    public function testWithoutEpubCheckTheStartIsRefused(): void
    {
        $this->runner->available = false;

        try {
            $this->checker->start($this->book);
            $this->fail('A run started without EPUBCheck.');
        } catch (EpubCheckUnavailableException $e) {
            $this->assertSame('EPUBCheck is not installed on the server.', $e->getMessage());
        }
        $this->assertSame([], $this->dispatched);
        $this->assertFileDoesNotExist($this->statusFile());
        $status = $this->checker->status($this->book);
        $this->assertFalse($status['available']);
        $this->assertSame('none', $status['status']);
    }

    public function testBeforeTheFirstRunTheStatusIsNone(): void
    {
        $this->assertSame([
            'available' => true,
            'status' => 'none',
            'queued_at' => null,
            'started_at' => null,
            'finished_at' => null,
            'stale' => false,
            'error' => null,
            'version' => null,
            'counts' => null,
            'problems' => null,
            'changed' => null,
        ], $this->checker->status($this->book));
    }

    public function testAStartQueuesARunNextToTheWorkingCopy(): void
    {
        $status = $this->checker->start($this->book);

        $this->assertSame('queued', $status['status']);
        $this->assertSame('2026-12-12T21:00:00+01:00', $status['queued_at']);
        $this->assertNull($status['started_at']);
        $this->assertFalse($status['stale']);
        $this->assertArrayNotHasKey('run_id', $status);
        $this->assertArrayNotHasKey('snapshot', $status);
        $this->assertCount(1, $this->dispatched);
        $this->assertSame(self::BOOK_ID, $this->dispatched[0]->bookId);
        $this->assertSame($this->storedRun()['run_id'], $this->dispatched[0]->runId);
        // Outside the files of the book, and gone with the working copy
        $this->assertSame(dirname($this->workspace->getContentDir(self::BOOK_ID)) . '/epubcheck.json', $this->statusFile());
        $this->editor->discard($this->book);
        $this->assertFileDoesNotExist($this->statusFile());
    }

    public function testASecondStartGetsTheRunAlreadyQueuedOrRunning(): void
    {
        $this->checker->start($this->book);
        $this->clock->modify('+2 minutes');

        $status = $this->checker->start($this->book);

        $this->assertSame('2026-12-12T21:00:00+01:00', $status['queued_at']);
        $this->assertCount(1, $this->dispatched);

        $this->runner->onCheck = function (): EpubCheckReport {
            $status = $this->checker->start($this->book);
            $this->assertSame('running', $status['status']);
            $this->assertSame('2026-12-12T21:02:00+01:00', $status['started_at']);

            return new EpubCheckReport('5.4.0', []);
        };
        $this->handle();
        $this->assertCount(1, $this->dispatched);
        $this->assertCount(1, $this->runner->checked);
    }

    public function testARunNoWorkerTookIsStaleAndReplaced(): void
    {
        $this->checker->start($this->book);
        $this->clock->modify('+14 minutes');
        $this->assertFalse($this->checker->status($this->book)['stale']);
        $this->clock->modify('+2 minutes');
        $this->assertTrue($this->checker->status($this->book)['stale']);

        $status = $this->checker->start($this->book);

        $this->assertSame('queued', $status['status']);
        $this->assertSame('2026-12-12T21:16:00+01:00', $status['queued_at']);
        $this->assertCount(2, $this->dispatched);
        $this->assertNotSame($this->dispatched[0]->runId, $this->dispatched[1]->runId);
        // The first message, when a worker finally takes it, is not the book's run any more
        $this->handle($this->dispatched[0]);
        $this->assertSame([], $this->runner->checked);
        $this->assertSame('queued', $this->checker->status($this->book)['status']);
        $this->handle($this->dispatched[1]);
        $this->assertSame('done', $this->checker->status($this->book)['status']);
    }

    public function testARunWhoseWorkerDiedIsStaleAndReplaced(): void
    {
        $this->checker->start($this->book);
        $this->jobs()->update(self::BOOK_ID, fn (array $run): array => ['status' => 'running', 'started_at' => '2026-12-12T21:00:00+01:00'] + $run);
        $this->clock->modify(sprintf('+%d seconds', BookEpubChecker::RUNNING_STALE_AFTER));
        $this->assertFalse($this->checker->start($this->book)['stale']);
        $this->assertCount(1, $this->dispatched);
        $this->clock->modify('+1 second');

        $status = $this->checker->start($this->book);

        $this->assertSame('queued', $status['status']);
        $this->assertCount(2, $this->dispatched);
    }

    public function testTheWorkerChecksTheWorkingCopyAsSaveWritesIt(): void
    {
        $style = $this->editor->readFile($this->book, EditorBook::STYLE);
        $this->editor->writeFile($this->book, EditorBook::STYLE, "p { margin: 1em }\n", $style['etag']);
        mkdir(dirname($this->statusFile()) . '/epubcheck-0123456789abcdef');
        $this->checker->start($this->book);
        $this->clock->modify('+5 seconds');
        $this->runner->onCheck = function (string $epubPath): EpubCheckReport {
            $this->assertSame(sprintf('%s/epubcheck-%s/book.epub', dirname($this->statusFile()), $this->dispatched[0]->runId), $epubPath);
            $this->assertSame('running', $this->checker->status($this->book)['status']);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($epubPath));
            $this->assertSame('mimetype', $zip->getNameIndex(0));
            $this->assertSame(\ZipArchive::CM_STORE, $zip->statIndex(0)['comp_method']);
            $this->assertSame(['mimetype', 'META-INF/container.xml', EditorBook::OPF_PATH, ...array_keys(EditorBook::entries())], array_map(fn (int $index): string => $zip->getNameIndex($index), range(0, $zip->numFiles - 1)));
            $this->assertSame("p { margin: 1em }\n", $zip->getFromName(EditorBook::STYLE));
            $zip->close();
            $this->clock->modify('+30 seconds');

            return EpubCheckReport::fromJson((string) file_get_contents(EpubCheckReportTest::FIXTURE));
        };

        $this->handle();

        $status = $this->checker->status($this->book);
        $this->assertSame('done', $status['status']);
        $this->assertSame('2026-12-12T21:00:05+01:00', $status['started_at']);
        $this->assertSame('2026-12-12T21:00:35+01:00', $status['finished_at']);
        $this->assertNull($status['error']);
        $this->assertSame('5.4.0', $status['version']);
        $this->assertSame(['error' => 5, 'warning' => 6, 'info' => 1], $status['counts']);
        $this->assertCount(10, $status['problems']);
        $this->assertSame(['path' => EditorBook::STYLE, 'line' => 1, 'column' => 13, 'severity' => 'error', 'message' => "An error occurred while parsing the CSS: Token '}' not allowed here, expecting a property value.", 'source' => 'CSS-008'], $status['problems'][0]);
        $this->assertSame(EditorBook::CHAPTER_3, $status['problems'][1]['path']);
        $this->assertFalse($status['changed']);
        $this->assertSame([], glob(dirname($this->statusFile()) . '/epubcheck-*'), 'The packed file and earlier runs\' folders are removed.');
        $this->assertSame(['epubcheck.json', 'content'], array_values(array_diff(scandir(dirname($this->statusFile()), \SCANDIR_SORT_DESCENDING), ['.', '..'])));
    }

    public function testTheStatusTellsWhenTheFilesChangedSinceTheRun(): void
    {
        $this->checker->start($this->book);
        $this->handle();
        $this->assertFalse($this->checker->status($this->book)['changed']);

        $chapter = $this->editor->readFile($this->book, EditorBook::CHAPTER_1);
        // Same size, another text, in the second of the run: only the content can tell
        $etag = $this->editor->writeFile($this->book, EditorBook::CHAPTER_1, str_replace('Chapter one', 'Chapter 1ne', $chapter['content']), $chapter['etag']);
        $this->assertTrue($this->checker->status($this->book)['changed']);

        // Written back as it was checked: nothing to check again
        $this->editor->writeFile($this->book, EditorBook::CHAPTER_1, $chapter['content'], $etag);
        $this->assertFalse($this->checker->status($this->book)['changed']);

        // Another list of files (added, removed or renamed by a tool)
        $this->session->setEntries([...$this->session->getEntries(), ['name' => 'OEBPS/Text/new.xhtml', 'sha1' => sha1(''), 'size' => 0]]);
        $this->assertTrue($this->checker->status($this->book)['changed']);
    }

    public function testAFileUntouchedSinceBeforeTheRunIsNotRead(): void
    {
        $content = $this->workspace->getContentDir(self::BOOK_ID) . '/' . EditorBook::STYLE;
        touch($content, time() - 60);
        $this->checker->start($this->book);
        $this->handle();

        // The same size and mtime: taken as unchanged without reading it (mtimes are whole seconds)
        $mtime = filemtime($content);
        file_put_contents($content, strtoupper((string) file_get_contents($content)));
        touch($content, $mtime);

        $this->assertFalse($this->checker->status($this->book)['changed']);
    }

    public function testAFailedRunKeepsItsReason(): void
    {
        $this->checker->start($this->book);
        $this->runner->onCheck = fn (): never => throw new EpubCheckException('Java ran out of memory checking the book (1 GB at most).');

        $this->handle();

        $status = $this->checker->status($this->book);
        $this->assertSame('failed', $status['status']);
        $this->assertSame('Java ran out of memory checking the book (1 GB at most).', $status['error']);
        $this->assertSame('2026-12-12T21:00:00+01:00', $status['finished_at']);
        $this->assertNull($status['problems']);
        $this->assertNull($status['changed']);
        $this->assertSame([], glob(dirname($this->statusFile()) . '/epubcheck-*'));
        // The run's lock is free again
        $this->assertTrue((new LockFactory($this->locks))->createLock('books_editor_epubcheck_' . self::BOOK_ID)->acquire());
        // And a new run may start at once
        $this->assertSame('queued', $this->checker->start($this->book)['status']);
    }

    public function testARunBeyondItsTimeIsAFailedRun(): void
    {
        $this->checker->start($this->book);
        $this->runner->onCheck = fn (): never => throw new EpubCheckTimeoutException('EPUBCheck did not finish within 10 minutes: it was stopped.');

        $this->handle();

        $status = $this->checker->status($this->book);
        $this->assertSame('failed', $status['status']);
        $this->assertSame('EPUBCheck did not finish within 10 minutes: it was stopped.', $status['error']);
    }

    public function testAnUnexpectedErrorIsAFailedRunToo(): void
    {
        $this->checker->start($this->book);
        $this->runner->onCheck = fn (): never => throw new \RuntimeException('No space left on device.');

        $this->handle();

        $this->assertSame('EPUBCheck could not be run: No space left on device.', $this->checker->status($this->book)['error']);
    }

    public function testARunFolderThatCannotBeCreatedIsAFailedRunAndLogged(): void
    {
        $this->checker->start($this->book);
        // Something in the way of the run's folder (permissions, a full disk would fail the same way)
        file_put_contents(sprintf('%s/epubcheck-%s', dirname($this->statusFile()), $this->dispatched[0]->runId), '');

        $this->handle();

        $status = $this->checker->status($this->book);
        $this->assertSame('failed', $status['status']);
        $this->assertStringStartsWith('EPUBCheck could not be run: the folder of the run cannot be created', $status['error']);
        $this->assertSame([], $this->runner->checked);
        $this->assertSame('error', $this->logs[0][0] ?? null);
    }

    public function testARunThatCannotBeStoredIsNotQueued(): void
    {
        $bookDir = dirname($this->statusFile());
        chmod($bookDir, 0555);
        try {
            $this->checker->start($this->book);
            $this->fail('A run that cannot be stored is refused.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The EPUBCheck run could not be stored.', $e->getMessage());
        } finally {
            chmod($bookDir, 0775);
        }

        $this->assertSame([], $this->dispatched);
        $this->assertFileDoesNotExist($this->statusFile());
    }

    public function testAnEarlierRunFolderThatCannotBeRemovedFailsTheRun(): void
    {
        $this->checker->start($this->book);
        // The folder of an earlier run that cannot be removed (a Java of a killed worker still holding it)
        $stuck = dirname($this->statusFile()) . '/epubcheck-earlier/inner';
        mkdir($stuck, 0775, true);
        touch($stuck . '/book.epub');
        chmod($stuck, 0555);
        try {
            $this->handle();
        } finally {
            // Wherever it is now: Filesystem::remove() renames a folder before removing it
            $folders = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname($this->statusFile()), \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($folders as $folder) {
                if ($folder->isDir()) {
                    chmod($folder->getPathname(), 0775);
                }
            }
        }

        $status = $this->checker->status($this->book);
        $this->assertSame('failed', $status['status']);
        $this->assertStringStartsWith('EPUBCheck could not be run: ', $status['error']);
        $this->assertSame([], $this->runner->checked);
    }

    public function testEpubCheckMissingOnTheWorkerIsAFailedRun(): void
    {
        $this->checker->start($this->book);
        $this->runner->onCheck = fn (): never => throw new EpubCheckException('EPUBCheck is not installed on the server.');

        $this->handle();

        $this->assertSame('EPUBCheck is not installed on the server.', $this->checker->status($this->book)['error']);
    }

    public function testAWorkingCopyDiscardedDuringTheRunLeavesNothingBehind(): void
    {
        $this->checker->start($this->book);
        $this->runner->onCheck = function (): EpubCheckReport {
            $this->editor->discard($this->book);

            return new EpubCheckReport('5.4.0', []);
        };

        $this->handle();

        $this->assertDirectoryDoesNotExist(dirname($this->statusFile()));
    }

    public function testAWorkingCopyDiscardedBeforeTheWorkerTakesTheRunIsNotChecked(): void
    {
        $this->checker->start($this->book);
        $this->editor->discard($this->book);

        $this->handle();

        $this->assertSame([], $this->runner->checked);
        $this->assertDirectoryDoesNotExist(dirname($this->statusFile()));
    }

    public function testAMessageHandledTwiceRunsOnce(): void
    {
        $this->checker->start($this->book);
        $this->handle();
        $finished = $this->checker->status($this->book)['finished_at'];
        $this->clock->modify('+1 minute');

        $this->handle();

        $this->assertCount(1, $this->runner->checked);
        $this->assertSame($finished, $this->checker->status($this->book)['finished_at']);
    }

    public function testABookGoneFromTheLibraryIsSkipped(): void
    {
        $this->checker->start($this->book);
        $this->bookExists = false;

        $this->handle();

        $this->assertSame([], $this->runner->checked);
    }

    public function testARunThatCannotBeQueuedIsAFailedRun(): void
    {
        $this->busFailure = new \RuntimeException('The database is down.');

        $status = $this->checker->start($this->book);

        $this->assertSame('failed', $status['status']);
        $this->assertSame('The run could not be queued: The database is down.', $status['error']);
        $this->assertSame([], $this->dispatched);
    }

    private function handle(?RunEpubCheckMessage $message = null): void
    {
        (new RunEpubCheckMessageHandler($this->checker))($message ?? $this->dispatched[array_key_last($this->dispatched)]);
    }

    private function statusFile(): string
    {
        return $this->fixture->path('share') . '/' . self::BOOK_ID . '/epubcheck.json';
    }

    private function storedRun(): array
    {
        return json_decode((string) file_get_contents($this->statusFile()), true);
    }

    private function jobs(): EpubCheckJobStore
    {
        return new EpubCheckJobStore($this->workspace, new LockFactory($this->locks));
    }

    private function checker(): BookEpubChecker
    {
        $books = $this->createStub(BookRepository::class);
        $books->method('find')->willReturnCallback(fn (mixed $id): ?Book => $this->bookExists && $id === self::BOOK_ID ? $this->book : null);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            if ($this->busFailure !== null) {
                throw $this->busFailure;
            }
            $this->dispatched[] = $message;

            return new Envelope($message);
        });

        return new BookEpubChecker(
            $this->editor,
            $books,
            new EpubPacker(),
            $this->runner,
            $this->jobs(),
            new EpubCheckProblemMapper(),
            $bus,
            new LockFactory($this->locks),
            $this->clock,
            new class ($this->logs) extends AbstractLogger {
                public function __construct(private array &$logs)
                {
                }

                public function log($level, \Stringable|string $message, array $context = []): void
                {
                    $this->logs[] = [(string) $level, (string) $message];
                }
            },
        );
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
        $sessions = $this->createStub(BookEditSessionRepository::class);
        $sessions->method('findForBook')->willReturnCallback(fn (): ?BookEditSession => $this->session);
        $sessions->method('markDirty')->willReturnCallback(function (): void {
            $this->session?->setDirty(true);
        });
        $sessions->method('countWithoutAnchor')->willReturn(['bookmarks' => 0, 'notes' => 0, 'positions' => 0]);

        return new BookEditor(
            $entityManager,
            $sessions,
            new BookFileLocator(),
            $this->workspace,
            new EpubPacker(),
            new EpubPackageReader(),
            new EpubTreeBuilder(),
            new BookMetadataUpdater(new EpubMetadataExtractor(new EpubPackageReader()), new BookFileLocator(), $this->createStub(CacheManager::class)),
            $this->createStub(BookUpdatePublisher::class),
            $this->createStub(CoverWarmup::class),
            new LockFactory(new InMemoryStore()),
        );
    }
}
