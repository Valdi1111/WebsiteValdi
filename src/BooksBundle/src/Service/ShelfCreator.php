<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Exception\ShelfConflictException;
use App\BooksBundle\Exception\ShelfFolderNotFoundException;
use App\BooksBundle\Model\ShelfPreview;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\CoreBundle\Model\FileManager\FileManagerRoot;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Finder\Finder;

/**
 * "Add shelf": tells what a shelf on a folder would hold (preview) and creates it. Both check the folder in the same
 * way (checkFreeFolder()) and take the same books (BookRepository::getWithPath()), so the preview shows what the creation
 * does.
 *
 * The lookups of a shelf by folder and by name, which decide what is already taken, are only here. Both are per
 * library: two libraries may each have a shelf "Saga" on "/Saga".
 */
class ShelfCreator
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BookFileLocator        $locator,
        private readonly BookRepository         $books,
        private readonly ShelfRepository        $shelves,
        private readonly BookCoverUrlGenerator  $coverUrlGenerator,
    ) {
    }

    /**
     * What create() would do with this folder, without changing anything.
     *
     * @throws InvalidBookPathException|ShelfFolderNotFoundException|ShelfConflictException as create(), for the folder
     */
    public function preview(Library $library, string $path): ShelfPreview
    {
        $path = $this->checkFreeFolder($library, $path);
        $books = $this->books->getWithPath($library, $path);
        $name = trim(substr($path, 1));

        return new ShelfPreview(
            path: $path,
            name: $name,
            nameAvailable: $this->isNameFree($library, $name),
            books: array_map($this->previewBook(...), $books),
            unregisteredCount: $this->countUnregistered($library, $path, $books),
        );
    }

    /**
     * Creates a shelf on a first-level folder of the library and attaches every book below that folder, also the ones
     * that are in another shelf.
     *
     * @throws InvalidBookPathException     for a path that could leave the library, or a deeper folder
     * @throws ShelfFolderNotFoundException for a folder that does not exist
     * @throws ShelfConflictException       when the folder or the name already has a shelf
     */
    public function create(Library $library, string $path, string $name): Shelf
    {
        $path = $this->checkFreeFolder($library, $path);
        $name = trim($name);
        $this->assertNameIsFree($library, $name);

        $shelf = new Shelf()
            ->setPath($path)
            ->setName($name)
            ->setLibrary($library);
        foreach ($this->books->getWithPath($library, $path) as $book) {
            $shelf->addBook($book);
        }
        $this->entityManager->persist($shelf);
        $this->entityManager->flush();

        return $shelf;
    }

    /**
     * @param ?Shelf $except the shelf being renamed, which may keep its name
     *
     * @throws ShelfConflictException when another shelf of the library has the name
     */
    public function assertNameIsFree(Library $library, string $name, ?Shelf $except = null): void
    {
        if (!$this->isNameFree($library, $name, $except)) {
            throw new ShelfConflictException('Another shelf already has this name.');
        }
    }

    /**
     * @param ?Shelf $except as in assertNameIsFree()
     */
    public function isNameFree(Library $library, string $name, ?Shelf $except = null): bool
    {
        $existing = $this->shelves->findOneBy(['library' => $library, 'name' => $name]);

        return $existing === null || $existing === $except;
    }

    /**
     * The folder in the form stored as Shelf::$path, once it is known that it can be the one of a shelf.
     *
     * Only first-level folders: "Add books" and "find new" give a new book the shelf of its first-level folder, so a
     * shelf on "/A/B" would never get the books added later, and would take its books away from the shelf of "/A".
     *
     * @throws InvalidBookPathException     for a path that could leave the library, or a deeper folder
     * @throws ShelfFolderNotFoundException for a folder that does not exist
     */
    public function checkFolder(Library $library, string $path): string
    {
        try {
            $path = $this->locator->normalize($path);
        } catch (InvalidBookPathException $e) {
            throw new InvalidBookPathException('Invalid shelf path.', previous: $e);
        }
        if (substr_count($path, '/') !== 1) {
            throw new InvalidBookPathException('A shelf must be a folder at the root of the library.');
        }
        if (!$library->getFilesystem()->directoryExists($path)) {
            throw new ShelfFolderNotFoundException('This folder does not exist in the library.');
        }

        return $path;
    }

    private function checkFreeFolder(Library $library, string $path): string
    {
        $path = $this->checkFolder($library, $path);
        if ($this->shelves->findOneBy(['library' => $library, 'path' => $path]) !== null) {
            throw new ShelfConflictException('This folder already has a shelf.');
        }

        return $path;
    }

    /**
     * @return array{id: ?int, title: ?string, url: string, cover_url: ?string, shelf: ?array{id: ?int, name: ?string}}
     */
    private function previewBook(Book $book): array
    {
        $metadata = $book->getBookMetadata();
        $shelf = $book->getShelf();

        return [
            'id' => $book->getId(),
            'title' => $metadata?->getTitle(),
            'url' => (string) $book->getUrl(),
            'cover_url' => $metadata?->hasCover()
                ? $this->coverUrlGenerator->url($book->getId(), $metadata->getCoverVersion(), BookMetadataNormalizer::FILTER_THUMB)
                : null,
            'shelf' => $shelf === null ? null : ['id' => $shelf->getId(), 'name' => $shelf->getName()],
        ];
    }

    /**
     * How many .epub files of the folder (any letter case of the extension, at any depth) are not registered. Only this
     * folder is walked, not the whole library as in "find new". Links and the temporary folder of the file manager are
     * left out, since "Add books" does not offer them, and so are the sub-folders that cannot be read; null when the
     * folder itself cannot be read.
     *
     * @param list<Book> $books the registered books of the folder
     */
    private function countUnregistered(Library $library, string $path, array $books): ?int
    {
        $folder = rtrim((string) $library->getBasePath(), '/') . $path;
        if (is_link($folder)) {
            return 0;
        }
        $registered = [];
        foreach ($books as $book) {
            $registered[(string) $book->getUrl()] = true;
        }

        $count = 0;
        try {
            $files = new Finder()
                ->files()
                ->in($folder)
                ->exclude(FileManagerRoot::UPLOADS_FOLDER)
                ->ignoreDotFiles(false)
                ->ignoreVCS(false)
                ->ignoreUnreadableDirs()
                ->filter(static fn (\SplFileInfo $file): bool => !$file->isLink() && strtolower($file->getExtension()) === 'epub');
            foreach ($files as $file) {
                if (!isset($registered[$path . '/' . $file->getRelativePathname()])) {
                    ++$count;
                }
            }
        } catch (\UnexpectedValueException) {
            // What a directory that cannot be opened throws
            return null;
        }

        return $count;
    }
}
