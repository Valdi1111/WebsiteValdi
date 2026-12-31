<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfSeries;
use App\BooksBundle\Model\SortedSeries;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\BookProgressRepository;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Service\Release\NewVolumeFinder;
use App\BooksBundle\Service\Release\RanobeDbClient;
use App\BooksBundle\Service\Release\ShelfSeriesSorter;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Model\Metadata\SeriesMetadataView;

/**
 * A shelf as the API answers it for its page: its series, its cover, how far one user is, and what is known of its
 * sub-folders.
 */
class ShelfView
{
    public function __construct(
        private readonly BookRepository          $bookRepository,
        private readonly BookProgressRepository  $progressRepository,
        private readonly ShelfMetadataRepository $metadataRepository,
        private readonly NextBookFinder          $nextBookFinder,
        private readonly BookFolderGrouper       $grouper,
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
        $series = $this->sorter->sortBooks($shelf, $books);
        $main = array_find($series, static fn (SortedSeries $row): bool => $row->series->isMain());
        $upcoming = self::linked($series, 'upcomingVolumes');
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
            'main_series' => $main === null ? null : ['owned' => $main->owned, 'total' => $main->total, 'book_ids' => $main->bookIds],
            'other_series' => self::otherSeries($series),
            'new_volumes' => self::linked($series, 'newVolumes'),
            'skipped_volumes' => self::linked($series, 'skippedVolumes'),
            'upcoming_volumes' => $upcoming,
        ] + SeriesMetadataView::of($shelf->getMangabakaId(), $metadata);
    }

    /**
     * The books of a shelf by folder (BookFolderGrouper), each sub-folder with what is known of it.
     *
     * @param list<Book> $books the ones of the shelf by path
     *
     * @return list<array{name: string, folder: string, part: ?array<string, mixed>, books: list<Book>}> the fields of `part`
     *         are in the README of the bundle (§4.3). It is null for the folder of the shelf
     */
    public function sections(Shelf $shelf, array $books): array
    {
        $series = $this->sorter->sortBooks($shelf, $books);
        $path = (string) $shelf->getPath();

        return array_map(fn (array $group): array => [
            'name' => $group['name'],
            'folder' => $group['folder'],
            'part' => $group['folder'] === $path ? null : $this->part($shelf, $group['name'], $this->sorter->countFolder($series, array_map(static fn (Book $book): int => (int) $book->getId(), $group['books']))),
            'books' => $group['books'],
        ], $this->grouper->group($books, $path, $shelf->getName()));
    }

    /**
     * One sub-folder of a shelf, without its books.
     *
     * @return array{name: string, folder: string, part: array<string, mixed>}
     *
     * @throws MetadataException when no book of the shelf is there
     */
    public function section(Shelf $shelf, string $folder): array
    {
        $section = array_find($this->sections($shelf, $this->bookRepository->findByShelf($shelf)), static fn (array $section): bool => $section['part'] !== null && $section['name'] === $folder)
            ?? throw MetadataException::notFound('No book of the shelf is in this folder.');

        return array_diff_key($section, ['books' => true]);
    }

    /**
     * @param ?array{series: ShelfSeries, owned: int, total: int, new_volumes: list<array{title: string, date: string}>, skipped_volumes: list<array{title: string, date: string}>} $count
     *        ShelfSeriesSorter::countFolder()
     *
     * @return array<string, mixed>
     */
    private function part(Shelf $shelf, string $folder, ?array $count): array
    {
        $part = $shelf->findPart($folder);
        $id = $count === null ? null : $count['series']->getRanobedbId();

        return [
            'ranobedb' => $count === null ? null : ['id' => $id, 'title' => $count['series']->getTitle(), 'url' => RanobeDbClient::url($id), 'manual' => $part?->getRanobedbId() === $id],
            'owned' => $count['owned'] ?? null,
            'total' => $count['total'] ?? null,
            'new_volumes' => $count['new_volumes'] ?? [],
            'skipped_volumes' => $count['skipped_volumes'] ?? [],
            'original_url' => $part?->getOriginalUrl(),
            'translation_group' => $part?->getTranslationGroup(),
        ] + SeriesMetadataView::of($part?->getMangabakaId(), $part);
    }

    /**
     * The volumes of every series, each with the page of its own one.
     *
     * @param list<SortedSeries>                              $series
     * @param 'newVolumes'|'skippedVolumes'|'upcomingVolumes' $list
     *
     * @return list<array{title: string, date: string, url: string}>
     */
    private static function linked(array $series, string $list): array
    {
        return array_merge(...array_map(static function (SortedSeries $row) use ($list): array {
            $url = RanobeDbClient::url($row->series->getRanobedbId());

            return array_map(static fn (array $volume): array => $volume + ['url' => $url], $row->$list);
        }, $series));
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
     * @return list<array<string, mixed>> the ones that RanobeDB relates to the main one, and that no book belongs to
     */
    private static function otherSeries(array $series): array
    {
        $others = array_filter($series, static fn (SortedSeries $row): bool => $row->bookIds === [] && !$row->series->isMain() && $row->series->getRelation() !== null);

        return array_map(static fn (SortedSeries $row): array => [
            'ranobedb_id' => $row->series->getRanobedbId(),
            'title' => $row->series->getTitle(),
            'url' => RanobeDbClient::url($row->series->getRanobedbId()),
            'relation' => $row->series->getRelation(),
            'total' => $row->total,
        ], array_values($others));
    }

    /**
     * Whether some of its books are in a sub-folder.
     */
    public function hasSubFolders(Shelf $shelf): bool
    {
        return array_any($this->bookRepository->findByShelf($shelf), static fn (Book $book): bool => BookFolderGrouper::folderOf((string) $book->getUrl(), (string) $shelf->getPath()) !== null);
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
