<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Model\SortedSeries;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\BookProgressRepository;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Service\Release\NewVolumeFinder;
use App\BooksBundle\Service\Release\RanobeDbClient;
use App\BooksBundle\Service\Release\ShelfSeriesSorter;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Model\Metadata\SeriesMetadataView;

/**
 * A shelf as the API answers it for its page: its series, its cover, and how far one user is.
 */
class ShelfView
{
    public function __construct(
        private readonly BookRepository          $bookRepository,
        private readonly BookProgressRepository  $progressRepository,
        private readonly ShelfMetadataRepository $metadataRepository,
        private readonly NextBookFinder          $nextBookFinder,
        private readonly ShelfSeriesSorter       $sorter,
        private readonly BookCoverUrlGenerator   $coverUrlGenerator,
    ) {
    }

    /**
     * @param list<Book>|null $books the ones of the shelf by path, when they are in memory already
     *
     * @return array<string, mixed> the fields are in the README of the bundle (§4.3)
     */
    public function detail(User $user, Shelf $shelf, ?array $books = null): array
    {
        $books ??= $this->bookRepository->findByShelf($shelf);
        $begun = $this->progressRepository->findBegun($user, $shelf);
        $metadata = $this->metadataRepository->find($shelf->getId());
        $series = $this->sorter->sort($shelf, array_map(static fn (Book $book): array => [
            'id' => (int) $book->getId(),
            'title' => $book->getBookMetadata()?->getTitle(),
            'url' => (string) $book->getUrl(),
        ], $books));
        $upcoming = array_merge(...array_column($series, 'upcomingVolumes'));
        usort($upcoming, NewVolumeFinder::compareDates(...));
        $stored = $this->coverUrlGenerator->stored($metadata, BookMetadataNormalizer::FILTER_COVER);
        $coverBook = $stored === null ? self::coverBook($series, $books) : null;

        return [
            'id' => $shelf->getId(),
            'name' => $shelf->getName(),
            'path' => $shelf->getPath(),
            'missing' => $shelf->isMissing(),
            'ranobedb_id' => $shelf->getRanobedbId(),
            'ranobedb_manual' => $shelf->isRanobedbManual(),
            'original_url' => $shelf->getOriginalUrl(),
            'translation_group' => $shelf->getTranslationGroup(),
            'cover_url' => $coverBook === null ? $stored : $this->coverUrlGenerator->url((int) $coverBook->getId(), $coverBook->getBookMetadata()->getCoverVersion(), BookMetadataNormalizer::FILTER_COVER),
            'cover_book_id' => $coverBook?->getId(),
            'cover_source' => $metadata?->getCoverSource() ?? CoverSource::Page,
            'read_count' => count(array_filter($begun, static fn (array $row): bool => $row['fraction'] >= 1)),
            'last_read' => $begun[0]['lastRead'] ?? null,
            'continue' => $this->toContinue($books, $begun),
            'series' => self::series($series),
            'new_volumes' => array_merge(...array_column($series, 'newVolumes')),
            'upcoming_volumes' => $upcoming,
        ] + SeriesMetadataView::of($shelf->getMangabakaId(), $metadata);
    }

    /**
     * @param list<SortedSeries> $series
     * @param list<Book>         $books
     */
    private static function coverBook(array $series, array $books): ?Book
    {
        $covers = [];
        foreach ($books as $book) {
            $covers[(int) $book->getId()] = $book->getBookMetadata()?->hasCover();
        }
        $id = ShelfSeriesSorter::findCoverBook($series, $covers);

        return array_find($books, static fn (Book $book): bool => $book->getId() === $id);
    }

    /**
     * @param list<SortedSeries> $series
     *
     * @return list<array<string, mixed>> the ones without any book last
     */
    private static function series(array $series): array
    {
        usort($series, static fn (SortedSeries $a, SortedSeries $b): int => ($a->bookIds === []) <=> ($b->bookIds === []));

        return array_map(static fn (SortedSeries $row): array => [
            'ranobedb_id' => $row->series->getRanobedbId(),
            'title' => $row->series->getTitle(),
            'url' => RanobeDbClient::url($row->series->getRanobedbId()),
            'relation' => $row->series->getRelation(),
            'manual' => $row->series->isManual(),
            'owned' => $row->owned,
            'total' => $row->total,
            'book_ids' => $row->bookIds,
            'new_volumes' => $row->newVolumes,
            'upcoming_volumes' => $row->upcomingVolumes,
        ], $series);
    }

    /**
     * As on the home page (Dashboard): the book read last, or the next one that is not finished, or the last one that was
     * left halfway. A book without its file is passed over, as if it were finished.
     *
     * @param list<Book>                                                              $books
     * @param list<array{id: int, fraction: float, lastRead: ?\DateTimeInterface}> $begun the ones read last first
     *
     * @return array{book_id: int, title: string, fraction: float}|null
     */
    private function toContinue(array $books, array $begun): ?array
    {
        if (($begun[0]['lastRead'] ?? null) === null) {
            return null;
        }
        $fractions = array_column($begun, 'fraction', 'id');
        $byId = $done = [];
        foreach ($books as $book) {
            $id = (int) $book->getId();
            $byId[$id] = $book;
            if ($book->isMissing() || ($fractions[$id] ?? 0) >= 1) {
                $done[$id] = $id;
            }
        }
        $left = array_find($begun, static fn (array $row): bool => !isset($done[$row['id']]));
        $book = $this->nextBookFinder->notFinished($byId[$begun[0]['id']] ?? null, $done, $books) ?? $byId[$left['id'] ?? 0] ?? null;

        return $book === null ? null : [
            'book_id' => (int) $book->getId(),
            'title' => $book->getBookMetadata()?->getTitle() ?: basename((string) $book->getUrl()),
            'fraction' => $fractions[$book->getId()] ?? 0.0,
        ];
    }
}
