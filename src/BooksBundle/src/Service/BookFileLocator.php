<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Exception\LibraryUnavailableException;
use App\BooksBundle\Model\BookFileStatus;
use App\CoreBundle\Model\FileManager\FileManagerRoot;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemReader;
use League\Flysystem\StorageAttributes;
use Psr\Log\LoggerInterface;

/**
 * Turns a path relative to a library (a book url, or a path sent by the browser) into the absolute path of the file,
 * refusing anything that could leave the library. It also tells a missing file from a library that cannot be reached:
 * the folder is gone or not readable, or it is empty, which is what the mount point of a disk that is not mounted
 * looks like. That is logged as an error, wherever it is found: the pages of the site answer it without failing, so
 * nothing else would tell of a disk that is not mounted.
 */
class BookFileLocator
{
    public function __construct(
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Relative path in the form stored as Book::$url: leading "/", forward slashes, no "." or ".." segments.
     *
     * @throws InvalidBookPathException
     */
    public function normalize(string $relativePath): string
    {
        if ($relativePath === '' || str_contains($relativePath, '\\') || str_contains($relativePath, "\0")) {
            throw new InvalidBookPathException('Invalid book path.');
        }
        $segments = array_values(array_filter(explode('/', $relativePath), static fn (string $segment): bool => $segment !== ''));
        foreach ($segments as $segment) {
            // Only whole ".." / "." segments: "I see.. Dragon summoning.epub" is a legitimate name
            if ($segment === '..' || $segment === '.') {
                throw new InvalidBookPathException('Invalid book path: directory traversal is forbidden.');
            }
        }
        if ($segments === []) {
            throw new InvalidBookPathException('Invalid book path.');
        }

        return '/' . implode('/', $segments);
    }

    /**
     * Absolute path of an existing file of the library.
     *
     * @throws InvalidBookPathException    when the path is not a plain relative path, or resolves outside the library
     * @throws LibraryUnavailableException when the folder of the library cannot be reached
     * @throws BookFileNotFoundException   when there is no such file
     */
    public function locate(Library $library, string $relativePath): string
    {
        $relativePath = $this->normalize($relativePath);
        $baseDir = $this->baseDir($library);
        $fullPath = $this->resolve($baseDir, $relativePath);
        if ($fullPath === null) {
            $this->refuseEmptyFolder($library, $baseDir);
            throw new BookFileNotFoundException(sprintf('File "%s" not found in library "%s".', $relativePath, $library->getName()));
        }

        return $fullPath;
    }

    /**
     * Absolute path of the file of a registered book.
     *
     * @throws InvalidBookPathException|LibraryUnavailableException|BookFileNotFoundException
     */
    public function locateBook(Book $book): string
    {
        $library = $book->getLibrary();
        if ($library === null) {
            throw new BookFileNotFoundException(sprintf('Book %d belongs to no library.', $book->getId()));
        }

        return $this->locate($library, (string) $book->getUrl());
    }

    /**
     * Whether the file of one book can be read now. A path the library refuses counts as missing: it is not served.
     */
    public function status(Book $book): BookFileStatus
    {
        try {
            $this->locateBook($book);
        } catch (LibraryUnavailableException) {
            return BookFileStatus::LibraryUnavailable;
        } catch (BookFileNotFoundException|InvalidBookPathException) {
            return BookFileStatus::Missing;
        }

        return BookFileStatus::Available;
    }

    /**
     * The ids of the books of a library whose file is missing, by the same rule as status(). No folder is
     * walked: PHP remembers the folders it has resolved, so a book costs two stat() of its file, one read of the disk.
     *
     * @param iterable<array{id: int, url: string}> $books
     *
     * @return list<int>
     *
     * @throws LibraryUnavailableException when the folder of the library cannot be reached
     */
    public function findMissing(Library $library, iterable $books): array
    {
        $baseDir = $this->baseDir($library);
        $missing = [];
        foreach ($books as ['id' => $id, 'url' => $url]) {
            try {
                $exists = $this->resolve($baseDir, $this->normalize($url)) !== null;
            } catch (InvalidBookPathException) {
                $exists = false;
            }
            if (!$exists) {
                $missing[] = $id;
            }
        }
        if ($missing !== []) {
            $this->refuseEmptyFolder($library, $baseDir);
        }

        return $missing;
    }

    /**
     * Whether a folder of the library is there: the one of a shelf.
     *
     * @param string $path as Shelf::$path
     *
     * @throws LibraryUnavailableException when the folder of the library cannot be reached
     */
    public function hasFolder(Library $library, string $path): bool
    {
        $baseDir = $this->baseDir($library);
        if (is_dir($baseDir . $path)) {
            return true;
        }
        $this->refuseEmptyFolder($library, $baseDir);

        return false;
    }

    /**
     * The .epub files of a folder of the library, at any depth (any letter case of the extension), with their size and
     * modification time. Symbolic links are left out (Library::getFilesystem()), and so are the files of an archive
     * that the file manager is still extracting.
     *
     * @return list<FileAttributes>
     */
    public function findEpubs(Library $library, string $folder = '/'): array
    {
        return $library->getFilesystem()
            ->listContents($folder, FilesystemReader::LIST_DEEP)
            ->filter(static fn (StorageAttributes $item): bool => $item->isFile()
                && strtolower(pathinfo($item->path(), PATHINFO_EXTENSION)) === 'epub'
                && !str_contains('/' . $item->path(), '/' . FileManagerRoot::UPLOADS_FOLDER . '/'))
            ->toArray();
    }

    /**
     * The real path of a file of the library, null when there is no such file.
     *
     * @param string $path as normalize() gives it
     *
     * @throws InvalidBookPathException when it is outside the library: realpath() resolves links
     */
    private function resolve(string $baseDir, string $path): ?string
    {
        $fullPath = realpath($baseDir . $path);
        if ($fullPath === false || !is_file($fullPath)) {
            return null;
        }
        if (!str_starts_with($fullPath, $baseDir . DIRECTORY_SEPARATOR)) {
            throw new InvalidBookPathException('Access denied: the path points outside the library.');
        }

        return $fullPath;
    }

    /**
     * The real path of the folder of a library.
     *
     * @throws LibraryUnavailableException
     */
    private function baseDir(Library $library): string
    {
        $baseDir = realpath((string) $library->getBasePath());
        if ($baseDir === false || !is_dir($baseDir)) {
            throw $this->unavailable(sprintf('The folder of library "%s" does not exist.', $library->getName()));
        }

        return $baseDir;
    }

    /**
     * Called once a file is missing: an empty (or unreadable) library folder means that its disk is not mounted,
     * rather than that the file is gone. Only the first entry is read.
     *
     * @throws LibraryUnavailableException
     */
    private function refuseEmptyFolder(Library $library, string $baseDir): void
    {
        try {
            $empty = !new \FilesystemIterator($baseDir)->valid();
        } catch (\UnexpectedValueException) {
            $empty = true;
        }
        if ($empty) {
            throw $this->unavailable(sprintf('The folder of library "%s" is empty or cannot be read: its disk may not be mounted.', $library->getName()));
        }
    }

    private function unavailable(string $message): LibraryUnavailableException
    {
        $this->logger?->error($message);

        return new LibraryUnavailableException($message);
    }
}
