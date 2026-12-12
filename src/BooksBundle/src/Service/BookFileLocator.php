<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\InvalidBookPathException;

/**
 * Turns a path relative to a library (a book url, or a path sent by the browser) into the absolute path of the file,
 * refusing anything that could leave the library.
 */
class BookFileLocator
{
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
     * @throws InvalidBookPathException  when the path is not a plain relative path, or resolves outside the library
     * @throws BookFileNotFoundException when there is no such file
     */
    public function locate(Library $library, string $relativePath): string
    {
        $relativePath = $this->normalize($relativePath);
        $baseDir = realpath((string) $library->getBasePath());
        if ($baseDir === false || !is_dir($baseDir)) {
            throw new \RuntimeException(sprintf('The folder of library "%s" does not exist.', $library->getName()));
        }
        $fullPath = realpath($baseDir . $relativePath);
        if ($fullPath === false || !is_file($fullPath)) {
            throw new BookFileNotFoundException(sprintf('File "%s" not found in library "%s".', $relativePath, $library->getName()));
        }
        // realpath() resolves links: a link pointing outside the library is refused
        if (!str_starts_with($fullPath, $baseDir . DIRECTORY_SEPARATOR)) {
            throw new InvalidBookPathException('Access denied: the path points outside the library.');
        }

        return $fullPath;
    }

    /**
     * Absolute path of the file of a registered book.
     *
     * @throws InvalidBookPathException|BookFileNotFoundException
     */
    public function locateBook(Book $book): string
    {
        $library = $book->getLibrary();
        if ($library === null) {
            throw new BookFileNotFoundException(sprintf('Book %d belongs to no library.', $book->getId()));
        }

        return $this->locate($library, (string) $book->getUrl());
    }
}
