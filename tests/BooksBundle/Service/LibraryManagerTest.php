<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Model\LibrarySummary;
use App\BooksBundle\Repository\LibraryRepository;
use App\BooksBundle\Service\LibraryManager;
use App\BooksBundle\Service\LibraryRoots;
use App\CoreBundle\Exception\InvalidLibraryFolderException;
use App\CoreBundle\Exception\LibraryConflictException;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Model\Library\LibraryFolder;
use App\CoreBundle\Service\Activity\ActivityLog;
use App\Tests\BooksBundle\Epub\EpubFixture;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Adding, renaming and deleting a library (LibraryManager) on temporary folders, with the library table as a list:
 * - add: the name is trimmed and free, the folder is stored with its links resolved, and it is never the folder of
 *   another library nor one above or below it, also when that library is behind a link or its disk is not mounted; what
 *   only the unique indexes see is a conflict too; one library is added at a time;
 * - delete: refused while there are books or shelves, counted once the row of the library is locked. Its operations leave
 *   the panel;
 * - nothing changes on disk.
 */
class LibraryManagerTest extends TestCase
{
    private EpubFixture $fixture;

    /** @var list<Library> the library table */
    private array $table = [];

    /** @var array{int, int} books and shelves of every library */
    private array $content = [0, 0];

    /** @var list<string> what reaches the database, in order */
    private array $calls = [];

    private ?\Throwable $flushError = null;
    private InMemoryStore $locks;

    /** @var list<array{ActivitySite, int}> the libraries whose operations left the panel */
    private array $forgotten = [];

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        foreach (['media/Novel/Saga', 'media/Novel 2', 'media/Comics', 'outside'] as $folder) {
            mkdir($this->fixture->path($folder), recursive: true);
        }
        $this->locks = new InMemoryStore();
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    private function library(int $id, string $name, string $folder): Library
    {
        $library = (new Library())->setName($name)->setBasePath($folder);
        (new \ReflectionProperty(Library::class, 'id'))->setValue($library, $id);

        return $this->table[] = $library;
    }

    private function manager(): LibraryManager
    {
        $libraries = $this->createStub(LibraryRepository::class);
        $libraries->method('findSummaries')->willReturnCallback(function (): array {
            $this->calls[] = $this->lockIsFree() ? 'read' : 'read while locked';

            return array_map(fn (Library $library): LibrarySummary => new LibrarySummary($library->getId(), $library->getName(), ...$this->content, basePath: $library->getBasePath()), $this->table);
        });
        // The collation of the column ignores letter case
        $libraries->method('findOneBy')->willReturnCallback(fn (array $criteria): ?Library => array_find(
            $this->table,
            static fn (Library $library): bool => mb_strtolower((string) $library->getName()) === mb_strtolower($criteria['name']),
        ));
        $libraries->method('countContent')->willReturnCallback(function (): array {
            $this->calls[] = 'count';

            return $this->content;
        });

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(function (Library $library): void {
            $this->calls[] = 'persist';
            $this->table[] = $library;
        });
        $entityManager->method('flush')->willReturnCallback(function (): void {
            if ($this->flushError !== null) {
                throw $this->flushError;
            }
            $this->calls[] = 'flush';
        });
        $entityManager->method('lock')->willReturnCallback(function (object $entity, LockMode|int $mode): void {
            $this->assertSame(LockMode::PESSIMISTIC_WRITE, $mode);
            $this->calls[] = 'lock';
        });
        $entityManager->method('remove')->willReturnCallback(function (Library $library): void {
            $this->calls[] = 'remove';
            $this->table = array_values(array_filter($this->table, static fn (Library $other): bool => $other !== $library));
        });
        $entityManager->method('wrapInTransaction')->willReturnCallback(function (callable $function) use ($entityManager): mixed {
            $this->calls[] = 'begin';
            $result = $function($entityManager);
            $this->calls[] = 'commit';

            return $result;
        });

        $activityLog = $this->createStub(ActivityLog::class);
        $activityLog->method('forgetLibrary')->willReturnCallback(function (ActivitySite $site, int $library): void {
            $this->forgotten[] = [$site, $library];
        });

        return new LibraryManager(
            $entityManager,
            $libraries,
            new LibraryRoots([$this->fixture->path('media'), 'media', $this->fixture->path('not mounted')]),
            new LockFactory($this->locks),
            $activityLog,
        );
    }

    /**
     * Whether nobody is adding a library now
     */
    private function lockIsFree(): bool
    {
        $lock = new LockFactory($this->locks)->createLock('books.libraries');
        $free = $lock->acquire();
        $lock->release();

        return $free;
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    private function assertRefused(string $exception, string $message, callable $action): void
    {
        try {
            $action();
            $this->fail('It must be refused.');
        } catch (InvalidLibraryFolderException|LibraryConflictException $e) {
            $this->assertSame([$exception, $message], [$e::class, $e->getMessage()]);
        }
        $this->assertTrue($this->lockIsFree(), 'The next one can be added');
    }

    public function testAddsALibrary(): void
    {
        $this->library(1, 'Novels', $this->fixture->path('media/Novel'));

        $library = $this->manager()->create('  Comics ', $this->fixture->path('media/Comics/'));

        $this->assertSame('Comics', $library->getName());
        $this->assertSame($this->fixture->path('media/Comics'), $library->getBasePath());
        $this->assertSame(['read while locked', 'persist', 'flush'], $this->calls);
        $this->assertTrue($this->lockIsFree());
        $this->assertSame([], array_diff((array) scandir($this->fixture->path('media/Comics')), ['.', '..']), 'Nothing is written there');
    }

    public function testAFolderThatStartsWithTheNameOfALibraryIsAnotherFolder(): void
    {
        $this->library(1, 'Novels', $this->fixture->path('media/Novel'));

        $this->assertSame($this->fixture->path('media/Novel 2'), $this->manager()->create('Novels 2', $this->fixture->path('media/Novel 2'))->getBasePath());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function overlaps(): iterable
    {
        yield 'the same folder' => ['media/Novel', 'media/Novel', 'This folder is already the library "Novels".'];
        yield 'stored with a trailing slash' => ['media/Novel/', 'media/Novel', 'This folder is already the library "Novels".'];
        yield 'inside a library' => ['media/Novel', 'media/Novel/Saga', 'This folder is inside the library "Novels".'];
        yield 'above a library' => ['media/Novel/Saga', 'media/Novel', 'This folder contains the library "Novels".'];
        yield 'a root above a library' => ['media/Novel', 'media', 'This folder contains the library "Novels".'];
        yield 'a library behind a link' => ['linked', 'media/Novel', 'This folder is already the library "Novels".'];
        yield 'a link to the folder of a library' => ['media/Novel', 'media/Link', 'This folder is already the library "Novels".'];
        yield 'above a library whose disk is not mounted' => ['media/Comics/Gone', 'media/Comics', 'This folder contains the library "Novels".'];
    }

    #[DataProvider('overlaps')]
    public function testTwoLibrariesNeverShareAFolder(string $existing, string $folder, string $message): void
    {
        symlink($this->fixture->path('media/Novel'), $this->fixture->path('linked'));
        symlink($this->fixture->path('media/Novel'), $this->fixture->path('media/Link'));
        $this->library(1, 'Novels', $this->fixture->path($existing));

        $this->assertRefused(LibraryConflictException::class, $message, fn () => $this->manager()->create('Other', $this->fixture->path($folder)));
        $this->assertNotContains('persist', $this->calls);
    }

    public function testANameAlreadyTaken(): void
    {
        $this->library(1, 'Novels', $this->fixture->path('media/Novel'));

        $this->assertRefused(LibraryConflictException::class, 'Another library already has this name.', fn () => $this->manager()->create(' novels ', $this->fixture->path('media/Comics')));
        $this->assertSame([], $this->calls);
    }

    public function testAFolderOutsideTheRoots(): void
    {
        $this->assertRefused(InvalidLibraryFolderException::class, 'This folder is not inside one of the allowed folders.', fn () => $this->manager()->create('Other', $this->fixture->path('outside')));
        $this->assertSame([], $this->calls);
    }

    public function testAPathTooLongForTheColumn(): void
    {
        $folder = 'media/' . implode('/', array_fill(0, 3, str_repeat('a', 90)));
        mkdir($this->fixture->path($folder), recursive: true);
        // Reached through a shorter path
        symlink($this->fixture->path($folder), $this->fixture->path('media/Short'));

        $this->assertRefused(InvalidLibraryFolderException::class, 'The path of this folder is too long.', fn () => $this->manager()->create('Other', $this->fixture->path('media/Short')));
    }

    public function testWhatOnlyTheIndexesSeeIsAConflictToo(): void
    {
        $this->flushError = new UniqueConstraintViolationException($this->createStub(DriverException::class), null);

        $message = 'Another library already has this name, or the same folder.';
        $this->assertRefused(LibraryConflictException::class, $message, fn () => $this->manager()->create('Comics', $this->fixture->path('media/Comics')));
        $this->assertRefused(LibraryConflictException::class, $message, fn () => $this->manager()->rename($this->library(1, 'Novels', '/x'), 'Other'));
    }

    public function testRenamesALibrary(): void
    {
        $library = $this->library(1, 'Novels', $this->fixture->path('media/Novel'));
        $this->library(2, 'Comics', $this->fixture->path('media/Comics'));

        $this->manager()->rename($library, ' Light novels ');
        $this->assertSame('Light novels', $library->getName());
        $this->manager()->rename($library, 'LIGHT novels');
        $this->assertSame('LIGHT novels', $library->getName(), 'Its own name, in another letter case');
        $this->assertSame(['flush', 'flush'], $this->calls);

        $this->assertRefused(LibraryConflictException::class, 'Another library already has this name.', fn () => $this->manager()->rename($library, 'Comics'));
        $this->assertSame('LIGHT novels', $library->getName());
        $this->assertSame($this->fixture->path('media/Novel'), $library->getBasePath());
    }

    public function testDeletesAnEmptyLibrary(): void
    {
        $file = $this->fixture->createFile('media/Novel/Vol 1.epub', 'a file nobody registered');
        $library = $this->library(1, 'Novels', $this->fixture->path('media/Novel'));

        $this->manager()->delete($library);

        $this->assertSame(['begin', 'lock', 'count', 'remove', 'commit'], $this->calls);
        $this->assertSame([], $this->table);
        $this->assertSame([[ActivitySite::Books, 1]], $this->forgotten);
        $this->assertFileExists($file);
    }

    /**
     * @return iterable<string, array{array{int, int}, string}>
     */
    public static function contents(): iterable
    {
        yield 'books and shelves' => [[846, 31], 'This library still has 846 books and 31 shelves: delete them first.'];
        yield 'one book' => [[1, 0], 'This library still has 1 book and 0 shelves: delete them first.'];
        yield 'one shelf' => [[0, 1], 'This library still has 0 books and 1 shelf: delete them first.'];
    }

    /**
     * @param array{int, int} $content
     */
    #[DataProvider('contents')]
    public function testALibraryWithBooksOrShelvesIsNotDeleted(array $content, string $message): void
    {
        $this->content = $content;
        $library = $this->library(1, 'Novels', $this->fixture->path('media/Novel'));

        $this->assertRefused(LibraryConflictException::class, $message, fn () => $this->manager()->delete($library));
        $this->assertSame(['begin', 'lock', 'count', 'commit'], $this->calls);
        $this->assertSame([$library], $this->table);
        $this->assertSame([], $this->forgotten);
    }

    public function testTheOverview(): void
    {
        $this->library(1, 'Novels', $this->fixture->path('media/Novel'));
        $this->library(4, 'Gone', $this->fixture->path('not mounted/Gone'));

        $overview = $this->manager()->overview();

        $this->assertSame(['Novels', 'Gone'], array_column($overview->libraries, 'name'));
        $this->assertSame([4], $overview->unavailable);
        $this->assertSame([$this->fixture->path('media'), $this->fixture->path('not mounted')], $overview->roots);
        $this->assertSame(['media'], $overview->ignoredRoots);
        $this->assertEquals(
            [new LibraryFolder($this->fixture->path('media/Comics'), false), new LibraryFolder($this->fixture->path('media/Novel 2'), false)],
            $overview->folders,
            'Not the folder of a library',
        );
        $this->assertSame(['read'], $this->calls);
        $this->assertDirectoryDoesNotExist($this->fixture->path('not mounted'));
    }

    public function testAFolderThatContainsALibraryLeadsToTheOthers(): void
    {
        foreach (['Novel/Inside', 'Manga', 'Mangaka'] as $folder) {
            mkdir($this->fixture->path('media/Comics/' . $folder), recursive: true);
        }
        $this->library(1, 'Novels', $this->fixture->path('media/Comics/Novel'));
        $this->library(2, 'Manga', $this->fixture->path('media/Comics/Manga'));
        $manager = $this->manager();

        $this->assertContainsEquals(new LibraryFolder($this->fixture->path('media/Comics'), true), $manager->overview()->folders);
        $this->assertEquals(
            [new LibraryFolder($this->fixture->path('media/Comics/Mangaka'), false)],
            $manager->foldersIn($this->fixture->path('media/Comics')),
            'Neither the folder of a library nor one that only starts with its name is mistaken',
        );
        $this->assertSame([], $manager->foldersIn($this->fixture->path('media/Comics/Novel')), 'Nothing inside a library');
        $this->assertRefused(InvalidLibraryFolderException::class, 'This folder is not inside one of the allowed folders.', fn () => $manager->foldersIn($this->fixture->path('outside')));
    }
}
