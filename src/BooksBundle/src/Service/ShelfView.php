<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\BookProgressRepository;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Service\Release\NewVolumeFinder;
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
        private readonly NewVolumeFinder         $newVolumeFinder,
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
        $volumes = $this->newVolumeFinder->find($shelf->getMainSeries(), array_map(static fn (Book $book): array => [
            'title' => $book->getBookMetadata()?->getTitle(),
            'url' => (string) $book->getUrl(),
        ], $books));
        $stored = $this->coverUrlGenerator->stored($metadata, BookMetadataNormalizer::FILTER_COVER);
        $coverBook = $stored === null ? array_find($books, static fn (Book $book): bool => $book->getBookMetadata()?->hasCover() ?? false) : null;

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
            'volumes_count' => self::countVolumes($books),
            'continue' => $this->toContinue($books, $begun),
            'new_volumes' => $volumes['new'],
            'upcoming_volumes' => $volumes['upcoming'],
        ] + SeriesMetadataView::of($shelf->getMangabakaId(), $metadata);
    }

    /**
     * Two editions of a volume, or short stories with its number, count once.
     *
     * @param list<Book> $books
     */
    private static function countVolumes(array $books): int
    {
        $volumes = [];
        foreach ($books as $book) {
            [$part, $number] = NewVolumeFinder::numberOf((string) $book->getBookMetadata()?->getTitle(), (string) $book->getUrl()) ?? [0, 0.5];
            if ($number === floor($number)) {
                $volumes["$part $number"] = true;
            }
        }

        return count($volumes);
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
