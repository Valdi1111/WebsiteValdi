<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookNote;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Model\Api\NoteListQuery;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\BookNoteRepository;
use App\CoreBundle\Entity\User;

/**
 * The notes of a user in the books of a library, grouped by book: the book with the newest note first, and the notes of
 * each in reading order.
 *
 * The reading order comes from the CFIs, which the database cannot compare: the notes are ordered here, from their ids
 * and CFIs alone, and only the ones of the page are read.
 */
class BookNoteList
{
    public function __construct(
        private readonly BookNoteRepository    $notes,
        private readonly BookCoverUrlGenerator $coverUrlGenerator,
    ) {
    }

    /**
     * One page of notes. A book whose notes do not fit goes on in the next page.
     *
     * @return array{groups: list<array{book: array{id: int, title: string, creator: ?string, cover_url: ?string}, notes: list<BookNote>}>, notes_count: int, total_count: int}
     *         `notes_count` counts the notes that match, `total_count` every note of the user in the library
     */
    public function page(Library $library, User $user, NoteListQuery $query): array
    {
        $ids = $this->ids($library, $user, $query);

        return [
            'groups' => $this->groups(array_slice($ids, $query->offset, $query->limit)),
            'notes_count' => count($ids),
            'total_count' => $query->isFiltered() ? $this->notes->countInLibrary($library, $user) : count($ids),
        ];
    }

    /**
     * Every note that matches, whatever the page of the query
     *
     * @return list<array{book: array{id: int, title: string, creator: ?string, cover_url: ?string}, notes: list<BookNote>}>
     */
    public function all(Library $library, User $user, NoteListQuery $query): array
    {
        return $this->groups($this->ids($library, $user, $query));
    }

    /**
     * @return list<int> the ids of the notes that match, in order
     */
    private function ids(Library $library, User $user, NoteListQuery $query): array
    {
        $byBook = [];
        foreach ($this->notes->search($library, $user, $query) as $row) {
            $byBook[(int) $row['bookId']][(int) $row['id']] = self::start($row['cfi']);
        }
        uasort($byBook, static fn (array $a, array $b): int => max(array_keys($b)) <=> max(array_keys($a)));

        $ids = [];
        foreach ($byBook as $starts) {
            // The steps of a CFI are numbers: 10 comes after 9
            uasort($starts, strnatcmp(...));
            array_push($ids, ...array_keys($starts));
        }

        return $ids;
    }

    /**
     * Where a highlight starts: "/6/8!/4/2/1:0" for "epubcfi(/6/8!/4/2,/1:0,/1:12)"
     */
    private static function start(string $cfi): string
    {
        return preg_replace(['/^epubcfi\(|\)$/', '/,([^,]*),.*$/s'], ['', '$1'], $cfi);
    }

    /**
     * @param list<int> $ids
     * @return list<array{book: array{id: int, title: string, creator: ?string, cover_url: ?string}, notes: list<BookNote>}>
     */
    private function groups(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $notes = $this->notes->findWithBooks($ids);
        $groups = [];
        foreach ($ids as $id) {
            // Deleted since the search
            if (!isset($notes[$id])) {
                continue;
            }
            $book = $notes[$id]->getBook();
            $groups[$book->getId()] ??= ['book' => $this->book($book), 'notes' => []];
            $groups[$book->getId()]['notes'][] = $notes[$id];
        }

        return array_values($groups);
    }

    /**
     * @return array{id: int, title: string, creator: ?string, cover_url: ?string} the title is the name of the file
     *                                                                             when the book has none
     */
    private function book(Book $book): array
    {
        $metadata = $book->getBookMetadata();

        return [
            'id' => $book->getId(),
            'title' => $metadata?->getTitle() ?: pathinfo((string) $book->getUrl(), PATHINFO_FILENAME),
            'creator' => $metadata?->getCreator(),
            'cover_url' => $metadata?->hasCover()
                ? $this->coverUrlGenerator->url($book->getId(), $metadata->getCoverVersion(), BookMetadataNormalizer::FILTER_THUMB)
                : null,
        ];
    }
}
