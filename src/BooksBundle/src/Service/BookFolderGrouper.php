<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;

/**
 * Groups books by the first folder below a base folder: the sub-folders of a shelf, or the first-level folders of the
 * library for the books in no shelf. The books right in the base folder make the first group; the other groups follow
 * in natural order of their names ("Part 2" before "Part 10"). Empty groups are never returned.
 */
class BookFolderGrouper
{
    /**
     * @param iterable<Book> $books ordered as each group should list them
     * @param string $basePath folder of the library the groups are below: a shelf path such as "/Overlord", or "/"
     * @param ?string $rootName name of the group of the books right in the base folder
     * @return list<array{name: ?string, folder: string, books: list<Book>}> `folder` is a path of the library
     */
    public function group(iterable $books, string $basePath, ?string $rootName): array
    {
        $base = rtrim($basePath, '/');
        $rootFolder = $base === '' ? '/' : $base;
        $root = ['name' => $rootName, 'folder' => $rootFolder, 'books' => []];
        $groups = [];
        foreach ($books as $book) {
            $url = (string) $book->getUrl();
            $parts = str_starts_with($url, $base . '/')
                ? explode('/', substr($url, strlen($base) + 1), 2)
                // A book outside the base folder (its file moved, or a letter case that differs) stays at the root
                : [];
            if (count($parts) < 2) {
                $root['books'][] = $book;
                continue;
            }
            $groups[$parts[0]] ??= ['name' => $parts[0], 'folder' => $base . '/' . $parts[0], 'books' => []];
            $groups[$parts[0]]['books'][] = $book;
        }
        uksort($groups, static fn (string $a, string $b): int => strnatcasecmp($a, $b));

        $result = $root['books'] === [] ? [] : [$root];
        foreach ($groups as $group) {
            $result[] = $group;
        }

        return $result;
    }
}
