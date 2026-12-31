<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookEditSession;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Repository\BookEditSessionRepository;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\CoverWarmup;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\Editor\BookFileOperations;
use App\BooksBundle\Service\Editor\EpubPacker;
use App\BooksBundle\Service\Editor\EpubReferences;
use App\BooksBundle\Service\Editor\EpubTreeBuilder;
use App\BooksBundle\Service\Editor\EpubWorkspace;
use App\BooksBundle\Service\Editor\XmlWellFormednessChecker;
use App\BooksBundle\Service\Epub\EpubMetadataExtractor;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\CoreBundle\Entity\User;
use App\Tests\BooksBundle\Epub\EpubFixture;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * The editor of a book on a temporary library, as BookEditorTest builds it (the real workspace, packer, package
 * reader and metadata updater; an in-memory session instead of the database), for the file operations tests. It
 * also records what the session repository is asked: the anchors renamed at a Save, the flushes.
 */
trait EditorTestHarness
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
    /** @var list<array<string, string>> the renames given to renameSectionHrefs() */
    private array $anchorRenames = [];
    private bool $anchorsFail = false;

    /**
     * @param callable(EpubFixture): string $create writes the book and returns its path
     */
    private function setUpBook(callable $create, ?EpubWorkspace $workspace = null): void
    {
        $this->fixture = new EpubFixture();
        $this->epub = $create($this->fixture);
        $library = (new Library())->setName('Test')->setBasePath($this->fixture->path('library'));
        (new \ReflectionProperty(Library::class, 'id'))->setValue($library, 3);
        $this->book = (new Book())->setUrl('/Series/Book.epub')->setLibrary($library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($this->book, self::BOOK_ID);
        $this->user = new User();
        $this->workspace = $workspace ?? new EpubWorkspace($this->fixture->path('share'));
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
        $sessions->method('countWithoutAnchor')->willReturn(['bookmarks' => 0, 'notes' => 0, 'positions' => 0]);
        $sessions->method('renameSectionHrefs')->willReturnCallback(function (Book $book, array $renames): int {
            if ($this->anchorsFail) {
                throw new \RuntimeException('The database is gone.');
            }
            $this->anchorRenames[] = $renames;

            return count($renames);
        });

        $publisher = $this->createStub(BookUpdatePublisher::class);
        $publisher->method('publish')->willReturnCallback(function (Book $book, string $action): void {
            $this->published[] = substr($action, strlen('book:'));
        });

        return new BookEditor(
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
    }

    private function operations(?BookEditor $editor = null): BookFileOperations
    {
        return new BookFileOperations($editor ?? $this->editor(), $this->workspace, new EpubReferences(new XmlWellFormednessChecker()));
    }

    /**
     * A file of the working copy as it is now.
     */
    private function workingFile(string $name): string
    {
        return (string) file_get_contents($this->workspace->getContentDir(self::BOOK_ID) . '/' . $name);
    }

    /**
     * The entries of the saved .epub, in zip order, with their content.
     *
     * @return array<string, string>
     */
    private function zipEntries(): array
    {
        $zip = new \ZipArchive();
        $zip->open($this->epub, \ZipArchive::RDONLY);
        $entries = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entries[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
        }
        $zip->close();

        return $entries;
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, array<string, mixed>> the files of a state by path
     */
    private static function filesOf(array $state): array
    {
        return array_column($state['files'], null, 'path');
    }
}
