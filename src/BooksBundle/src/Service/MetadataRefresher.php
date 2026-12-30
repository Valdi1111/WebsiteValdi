<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Repository\BookRepository;

/**
 * "Refresh metadata": reads the metadata and the cover of the books again from their files, on the worker
 * (BookWorkRunner). A book open in the EPUB editor is read from its file, without the changes that are not saved.
 *
 * @phpstan-import-type Work from BookWorkProgress
 */
class MetadataRefresher
{
    public function __construct(
        private readonly MetadataRefreshProgress $progress,
        private readonly BookRepository          $bookRepository,
        private readonly BookWorkRunner          $runner,
    ) {
    }

    /**
     * Queues some books, the ones of a shelf (`none`: in no shelf), or the whole library without either. What is not in
     * the library is left out.
     *
     * @param ?list<int> $books
     *
     * @return array<string, mixed> its state without the list, for the API
     */
    public function start(Library $library, ?array $books, ?string $shelf): array
    {
        return $this->runner->start($this->progress->of($library), $this->bookRepository->findIds($library, $books, $shelf));
    }

    /**
     * @return Work|null its state, null when nothing was queued
     */
    public function run(Library $library): ?array
    {
        $libraryId = (int) $library->getId();

        return $this->runner->run($this->progress->of($library), BookUpdatePublisher::RECREATE, function (int $id) use ($libraryId): Book|array|null {
            $book = $this->bookRepository->find($id);
            if ($book === null || $book->getLibraryId() !== $libraryId) {
                // Deleted since it was queued
                return null;
            }
            $error = $this->runner->read($book);

            return $error === null ? $book : ['path' => (string) $book->getUrl(), 'library_id' => $libraryId, 'shelf_id' => $book->getShelfId(), 'error' => $error];
        });
    }
}
