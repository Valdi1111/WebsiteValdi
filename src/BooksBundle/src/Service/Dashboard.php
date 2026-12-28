<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\BookProgressRepository;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\LibraryRepository;
use App\CoreBundle\Entity\User;

/**
 * The rows of the home page: what the user goes on reading, one book for each series, then the last books added to each
 * library. The number of queries depends on the number of libraries only.
 */
class Dashboard
{
    private const int LIMIT = 20;

    public function __construct(
        private readonly LibraryRepository      $libraryRepository,
        private readonly BookRepository         $bookRepository,
        private readonly BookProgressRepository $progressRepository,
        private readonly NextBookFinder         $nextBookFinder,
        private readonly BookCoverUrlGenerator  $coverUrlGenerator,
    ) {
    }

    /**
     * @return array{continue: list<array<string, mixed>>, libraries: list<array{id: int, name: string, items: list<array<string, mixed>>}>}
     */
    public function get(User $user): array
    {
        return ['continue' => $this->toContinue($user), 'libraries' => $this->recentlyAdded()];
    }

    /**
     * For each series the book read last, or the next one that is not finished (NextBookFinder). When there is none, the
     * last one the user left halfway.
     *
     * @return list<array<string, mixed>> the series read last first
     */
    private function toContinue(User $user): array
    {
        $begun = $this->progressRepository->findBegun($user);
        $finished = array_column(array_filter($begun, static fn (array $row): bool => $row['fraction'] >= 1), 'id', 'id');
        $shelvesLeft = $finished === [] ? [] : $this->bookRepository->findShelvesLeft($user);

        $series = $ids = $shelves = $libraries = [];
        $halfway = 0;
        foreach (self::bySeries($begun) as $rows) {
            $last = $rows[0];
            $left = array_find($rows, static fn (array $row): bool => $row['fraction'] < 1);
            if ($last['lastRead'] === null || ($left === null && $last['shelf'] !== null && !in_array((int) $last['shelf'], $shelvesLeft, true))) {
                continue;
            }
            $series[] = ['last' => $last, 'left' => $left];
            $ids[] = $last['id'];
            if ($left !== null) {
                $ids[] = $left['id'];
            }
            if ($last['fraction'] >= 1) {
                $last['shelf'] === null ? $libraries[] = (int) $last['library'] : $shelves[] = (int) $last['shelf'];
            }
            // These have an item for sure: the series after them are not shown
            if ($left !== null && ++$halfway === self::LIMIT) {
                break;
            }
        }
        if ($series === []) {
            return [];
        }

        $books = $this->bookRepository->findTogether($ids, $shelves, $libraries);
        $fractions = array_column($begun, 'fraction', 'id');

        $items = [];
        foreach ($series as ['last' => $last, 'left' => $left]) {
            $book = $this->notFinished($books[$last['id']] ?? null, $finished, array_values($books)) ?? $books[$left['id'] ?? 0] ?? null;
            if ($book !== null) {
                $items[] = $this->book($book) + ['fraction' => $fractions[$book->getId()] ?? 0, 'last_read' => $last['lastRead']];
            }
        }

        return array_slice($items, 0, self::LIMIT);
    }

    /**
     * A series is a shelf. For the books in no shelf it is their first-level folder, as on the page "Not in shelves"; a
     * book right in the folder of the library is alone.
     *
     * @template T of array{id: int, url: string, shelf: ?int, library: int}
     *
     * @param list<T> $rows
     *
     * @return array<string, non-empty-list<T>> in the order of the first book of each
     */
    private static function bySeries(array $rows): array
    {
        $series = [];
        foreach ($rows as $row) {
            $folder = explode('/', $row['url'], 3);
            $key = match (true) {
                $row['shelf'] !== null => 'shelf ' . $row['shelf'],
                isset($folder[2]) => 'folder ' . $row['library'] . '/' . $folder[1],
                default => 'book ' . $row['id'],
            };
            $series[$key][] = $row;
        }

        return $series;
    }

    /**
     * The book, or the first one after it that the user has not finished.
     *
     * @param array<int, int> $finished ids, by id
     * @param list<Book>      $books    with every book of its shelf
     */
    private function notFinished(?Book $book, array $finished, array $books): ?Book
    {
        $seen = [];
        while ($book !== null && isset($finished[$book->getId()])) {
            // After a book without a number, the next one by file name can be a lower volume
            if (isset($seen[$book->getId()])) {
                return null;
            }
            $seen[$book->getId()] = true;
            $book = $this->nextBookFinder->find($book, $books);
        }

        return $book;
    }

    /**
     * @return list<array{id: int, name: string, items: list<array<string, mixed>>}> the library with the newest book
     *         first, without the ones that have none
     */
    private function recentlyAdded(): array
    {
        $libraries = [];
        foreach ($this->libraryRepository->findAll() as $library) {
            $items = array_map(
                fn (Book $book): array => $this->book($book) + ['created' => $book->getCreated()],
                $this->bookRepository->findRecentlyAdded($library, self::LIMIT),
            );
            if ($items !== []) {
                $libraries[] = ['id' => $library->getId(), 'name' => $library->getName(), 'items' => $items];
            }
        }
        usort($libraries, static fn (array $a, array $b): int => $b['items'][0]['created'] <=> $a['items'][0]['created']);

        return $libraries;
    }

    /**
     * @return array{id: int, library_id: int, shelf_id: ?int, title: ?string, creator: ?string, series: ?string, cover_url: ?string}
     */
    private function book(Book $book): array
    {
        $metadata = $book->getBookMetadata();

        return [
            'id' => (int) $book->getId(),
            'library_id' => (int) $book->getLibraryId(),
            'shelf_id' => $book->getShelfId(),
            'title' => $metadata?->getTitle(),
            'creator' => $metadata?->getCreator(),
            'series' => $metadata?->getSeries(),
            'cover_url' => $metadata?->hasCover() ? $this->coverUrlGenerator->url((int) $book->getId(), $metadata->getCoverVersion(), BookMetadataNormalizer::FILTER_THUMB) : null,
        ];
    }
}
