<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Model\Epub\EpubArchive;
use App\BooksBundle\Model\Epub\EpubCreator;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Service\Epub\EpubMetadataExtractor;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;

/**
 * Reads the metadata of a book from its file and writes them into its BookMetadata: the one place used by "Add books",
 * "Refresh metadata" and the EPUB editor. The browser no longer reads the file for this.
 */
class BookMetadataUpdater
{
    private const int MAX_COLUMN_LENGTH = 255;

    public const array FIELDS = ['identifier', 'title', 'creator', 'creators', 'publisher', 'language', 'rights', 'publication', 'modified', 'series', 'series_index', 'cover'];

    public function __construct(
        private readonly EpubMetadataExtractor $extractor,
        private readonly BookFileLocator       $locator,
        private readonly CacheManager          $cacheManager,
    ) {
    }

    /**
     * Writes the metadata read from the file into the book (its BookMetadata is created when missing), which is not missing
     * on the disk then; does not flush. The cached thumbnails are removed when the cover changed, or always with
     * $refreshCover ("Refresh metadata").
     *
     * @return array<string, array{old: ?string, new: ?string}> the fields that changed, as text
     *
     * @throws InvalidBookPathException|BookFileNotFoundException|EpubReadException when the file cannot be read
     */
    public function update(Book $book, bool $refreshCover = false): array
    {
        $metadata = $book->getBookMetadata() ?? new BookMetadata();
        $changes = $this->applyAndCompare($book, $metadata, self::snapshot($metadata));
        // Only now: the caller saves the book also when its file cannot be read
        $book->setBookMetadata($metadata)->setMissing(false);
        if ($book->getId() !== null && ($refreshCover || isset($changes['cover']))) {
            $this->cacheManager->remove((string) $book->getId(), BookMetadataNormalizer::FILTERS);
        }

        return $changes;
    }

    /**
     * What update() would change, without changing anything (the entity, the thumbnails).
     *
     * @return array<string, array{old: ?string, new: ?string}>
     *
     * @throws InvalidBookPathException|BookFileNotFoundException|EpubReadException
     */
    public function preview(Book $book): array
    {
        $current = $book->getBookMetadata() ?? new BookMetadata();

        // A copy that Doctrine does not track
        return $this->applyAndCompare($book, clone $current, self::snapshot($current));
    }

    /**
     * @param array<string, ?string> $before
     *
     * @return array<string, array{old: ?string, new: ?string}>
     */
    private function applyAndCompare(Book $book, BookMetadata $metadata, array $before): array
    {
        $this->apply($book, $metadata);
        $after = self::snapshot($metadata);

        $changes = [];
        foreach (self::FIELDS as $field) {
            if ($before[$field] !== $after[$field]) {
                $changes[$field] = ['old' => $before[$field], 'new' => $after[$field]];
            }
        }

        return $changes;
    }

    private function apply(Book $book, BookMetadata $metadata): void
    {
        $archive = EpubArchive::open($this->locator->locateBook($book));
        try {
            $epub = $this->extractor->extract($archive);
            $crc = $epub->cover !== null ? $archive->getCrc($epub->cover->path) : null;
        } finally {
            $archive->close();
        }

        $creators = $epub->creators === [] ? null : array_map(static fn (EpubCreator $creator): array => $creator->toArray(), $epub->creators);
        // MySQL gives JSON objects back with its own key order: only a different content is a change
        if (self::canonicalCreators($creators) !== self::canonicalCreators($metadata->getCreators())) {
            $metadata->setCreators($creators);
        }
        $coverPath = $epub->cover !== null && mb_strlen($epub->cover->path) <= self::MAX_COLUMN_LENGTH ? $epub->cover->path : null;
        $metadata
            ->setIdentifier($epub->identifier)
            ->setTitle($epub->title)
            // Many authors could exceed the column; the full list stays in creators
            ->setCreator($epub->getAuthors() === null ? null : mb_substr($epub->getAuthors(), 0, self::MAX_COLUMN_LENGTH))
            ->setPublisher($epub->publisher)
            ->setLanguage($epub->language)
            ->setRights($epub->rights)
            ->setPublication($epub->publication)
            ->setModified($epub->modified)
            ->setSeries($epub->series)
            // As the DECIMAL(6,2) column gives it back, so an unchanged index is not a change
            ->setSeriesIndex($epub->seriesIndex === null ? null : number_format((float) $epub->seriesIndex, 2, '.', ''))
            ->setCoverEntry($coverPath, $crc === null ? null : sprintf('%08x', $crc));
        // An entry name too long for its column is not stored: BookCoverLoader finds the cover again from the file
        if ($epub->cover !== null && $coverPath === null) {
            $metadata->setCover(true);
        }
    }

    /**
     * The creators as JSON with a fixed key order, to compare them whatever order the database returned.
     *
     * @param list<array<string, mixed>>|null $creators
     */
    private static function canonicalCreators(?array $creators): ?string
    {
        if ($creators === null) {
            return null;
        }

        return json_encode(array_map(static fn (array $creator): array => [
            'name' => $creator['name'] ?? null,
            'role' => $creator['role'] ?? null,
            'file_as' => $creator['file_as'] ?? null,
            'kind' => $creator['kind'] ?? null,
        ], $creators), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array<string, ?string>
     */
    private static function snapshot(BookMetadata $metadata): array
    {
        // epubjs stored "" for a missing value: it becomes NULL, which is not a change worth reporting
        $text = static fn (?string $value): ?string => $value === '' ? null : $value;

        return [
            'identifier' => $text($metadata->getIdentifier()),
            'title' => $text($metadata->getTitle()),
            'creator' => $text($metadata->getCreator()),
            'creators' => self::canonicalCreators($metadata->getCreators()),
            'publisher' => $text($metadata->getPublisher()),
            'language' => $text($metadata->getLanguage()),
            'rights' => $text($metadata->getRights()),
            'publication' => $metadata->getPublication()?->format('Y-m-d'),
            'modified' => $metadata->getModified()?->format('Y-m-d\TH:i:s\Z'),
            'series' => $metadata->getSeries(),
            'series_index' => $metadata->getSeriesIndex(),
            'cover' => $metadata->getCoverPath() !== null
                ? $metadata->getCoverPath() . ' (' . $metadata->getCoverVersion() . ')'
                : ($metadata->hasCover() ? '(entry name too long to store)' : null),
        ];
    }
}
