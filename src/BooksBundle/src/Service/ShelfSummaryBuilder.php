<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfMetadata;
use App\BooksBundle\Model\ShelfSummary;
use App\BooksBundle\Model\SortedSeries;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Service\Release\NewVolumeFinder;
use App\BooksBundle\Service\Release\ShelfSeriesSorter;

/**
 * Builds the shelves index from one row per book (BookRepository::shelfStatistics()), so that no shelf loads its
 * books: the counts, the progress of the user, the dates, the cover and the new and skipped volumes of every shelf, plus
 * the same summary for the books in no shelf, and the upcoming volumes of all the shelves together.
 */
class ShelfSummaryBuilder
{
    public function __construct(
        private readonly BookCoverUrlGenerator $coverUrlGenerator,
        private readonly ShelfSeriesSorter     $sorter,
    ) {
    }

    /**
     * @param iterable<Shelf> $shelves in the order to return them
     * @param list<array{shelfId: int|string|null, id: int, url: string, created: \DateTimeInterface, title: ?string, cover: ?bool, coverVersion: ?string, missing: bool, fraction: ?float, lastRead: ?\DateTimeInterface}> $rows ordered by path
     * @param array<int, ShelfMetadata> $metadata of the shelves that have any, by their id
     * @return array{shelves: list<ShelfSummary>, not_in_shelves: ShelfSummary, upcoming_volumes: list<array{title: string, date: string, shelf: array{id: int, name: string}}>}
     *         the volumes by date
     */
    public function build(iterable $shelves, array $rows, array $metadata = []): array
    {
        $buckets = [];
        foreach ($rows as $row) {
            $key = $row['shelfId'] === null ? 'none' : (int) $row['shelfId'];
            $buckets[$key][] = $row;
        }

        $summaries = $upcoming = [];
        foreach ($shelves as $shelf) {
            $books = $buckets[$shelf->getId()] ?? [];
            $series = $this->sorter->sort($shelf, $books);
            $summaries[] = $this->summary($shelf->getId(), $shelf->getName(), $shelf->getPath(), $books, $series, $shelf->isMissing(), $metadata[$shelf->getId()] ?? null);
            foreach (array_merge(...array_column($series, 'upcomingVolumes')) as $volume) {
                $upcoming[] = $volume + ['shelf' => ['id' => $shelf->getId(), 'name' => $shelf->getName()]];
            }
        }
        usort($upcoming, NewVolumeFinder::compareDates(...));

        return [
            'shelves' => $summaries,
            'not_in_shelves' => $this->summary(null, null, null, $buckets['none'] ?? []),
            'upcoming_volumes' => $upcoming,
        ];
    }

    /**
     * @param list<array{id: int, url: string, created: \DateTimeInterface, cover: ?bool, coverVersion: ?string, missing: bool, fraction: ?float, lastRead: ?\DateTimeInterface}> $rows
     * @param list<SortedSeries> $series
     * @param ?ShelfMetadata $metadata also with the cover an admin chose. Else it is the one of a book (ShelfSeriesSorter::findCoverBook())
     */
    private function summary(?int $id, ?string $name, ?string $path, array $rows, array $series = [], bool $missing = false, ?ShelfMetadata $metadata = null): ShelfSummary
    {
        $coverUrl = $this->coverUrlGenerator->stored($metadata, BookMetadataNormalizer::FILTER_THUMB);
        $read = $reading = $missingBooks = 0;
        $lastRead = $lastAdded = null;
        $coverBook = $coverUrl === null ? ShelfSeriesSorter::findCoverBook($series, array_column($rows, 'cover', 'id')) : null;
        $folders = [];
        // The books in no shelf are counted in the folders of the library root
        $base = rtrim($path ?? '', '/') . '/';
        foreach ($rows as $row) {
            $fraction = (float) ($row['fraction'] ?? 0);
            if ($fraction >= 1) {
                ++$read;
            } elseif ($fraction > 0) {
                ++$reading;
            }
            if ($row['missing']) {
                ++$missingBooks;
            }
            // A progress at the very start is only the row "Add books" creates for the admin
            if ($fraction > 0 && $row['lastRead'] !== null && ($lastRead === null || $row['lastRead'] > $lastRead)) {
                $lastRead = $row['lastRead'];
            }
            if ($lastAdded === null || $row['created'] > $lastAdded) {
                $lastAdded = $row['created'];
            }
            if ($row['id'] === $coverBook) {
                // Null while its thumbnail waits: the one of the next book is another volume
                $coverUrl = $this->coverUrlGenerator->url($row['id'], $row['coverVersion'], BookMetadataNormalizer::FILTER_THUMB);
            }
            if (str_starts_with($row['url'], $base)) {
                $parts = explode('/', substr($row['url'], strlen($base)), 2);
                if (count($parts) === 2) {
                    $folders[$parts[0]] = true;
                }
            }
        }

        return new ShelfSummary(
            id: $id,
            name: $name,
            path: $path,
            booksCount: count($rows),
            readCount: $read,
            readingCount: $reading,
            foldersCount: count($folders),
            lastRead: $lastRead,
            lastAdded: $lastAdded,
            coverBookId: $coverBook,
            coverUrl: $coverUrl,
            newVolumes: array_merge(...array_column($series, 'newVolumes')),
            skippedVolumes: array_merge(...array_column($series, 'skippedVolumes')),
            authors: $metadata?->getAuthors() ?? [],
            genres: $metadata?->getGenres() ?? [],
            status: $metadata?->getStatus(),
            contentRating: $metadata?->getContentRating(),
            licensed: $metadata?->isLicensed(),
            missing: $missing,
            missingCount: $missingBooks,
        );
    }
}
