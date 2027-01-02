<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookBookmark;
use App\BooksBundle\Entity\BookNote;
use App\BooksBundle\Entity\BookProgress;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Exception\LibraryUnavailableException;
use App\BooksBundle\Model\Api\BookAddInput;
use App\BooksBundle\Model\Api\BookListQuery;
use App\BooksBundle\Model\Api\BookmarkInput;
use App\BooksBundle\Model\Api\BookmarkUpdateInput;
use App\BooksBundle\Model\Api\MetadataRefreshInput;
use App\BooksBundle\Model\Api\NoteInput;
use App\BooksBundle\Model\Api\NoteUpdateInput;
use App\BooksBundle\Model\Api\PositionInput;
use App\BooksBundle\Model\Channel;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Normalizer\BookNormalizer;
use App\BooksBundle\Repository\BookBookmarkRepository;
use App\BooksBundle\Repository\BookNoteRepository;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\BookAdder;
use App\BooksBundle\Service\BookAddProgress;
use App\BooksBundle\Service\BookCoverLoader;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookFolderGrouper;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\FileChecker;
use App\BooksBundle\Service\Metadata\ShelfMetadataRefresher;
use App\BooksBundle\Service\MetadataRefresher;
use App\BooksBundle\Service\NextBookFinder;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Metadata\MetadataFilter;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_USER_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}', name: 'api_libraries_id_', requirements: ['library' => '\d+'], format: 'json')]
class ApiBooksController extends AbstractController
{
    use BookProblemTrait;

    private Library $library;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BookFileLocator        $locator,
    )
    {
    }

    protected function getLibrary(): Library
    {
        return $this->library;
    }

    public function setLibrary(#[MapEntity(id: 'library', message: "Library not found.")] Library $library): void
    {
        $this->library = $library;
    }

    #[Route('/books/{book}/book.epub', name: 'books_id_epub_extension', requirements: ['book' => '\d+'], methods: ['GET'], priority: 10)]
    #[Route('/books/{book}/epub', name: 'books_id_epub', requirements: ['book' => '\d+'], methods: ['GET'], priority: 10)]
    public function apiEpubId(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        $this->assertBookInLibrary($book);

        return $this->serveEpub((string) $book->getUrl());
    }

    /**
     * Serves a file of the library inline, confined to its folder (BookFileLocator), with Range support. 404 when it is
     * missing, 503 when the library cannot be reached.
     */
    private function serveEpub(string $relativePath): Response
    {
        try {
            $fullPath = $this->locate($relativePath);
        } catch (BookFileNotFoundException $e) {
            return $this->fileProblem($e);
        }

        // BinaryFileResponse automatically handles Range headers (HTTP 206 Partial Content)
        $response = $this->file(
            $fullPath,
            fileName: basename($fullPath),
            disposition: ResponseHeaderBag::DISPOSITION_INLINE
        );

        // Required when the client fetches the endpoint via range/CORS requests
        $response->headers->set('Access-Control-Expose-Headers', 'Content-Range, Accept-Ranges, Content-Length');

        return $response;
    }

    /**
     * Absolute path of a file of the current library: 400 for a path that could leave it.
     *
     * @throws BookFileNotFoundException when it does not exist, or the library cannot be reached (see fileProblem())
     */
    private function locate(string $relativePath): string
    {
        try {
            return $this->locator->locate($this->getLibrary(), $relativePath);
        } catch (InvalidBookPathException $e) {
            throw new BadRequestHttpException($e->getMessage(), $e);
        }
    }

    /**
     * The {book} of the URL must belong to its {library}. BookLibraryListener checks it for every action: the calls
     * here came first.
     */
    private function assertBookInLibrary(Book $book): void
    {
        if ($book->getLibraryId() !== $this->getLibrary()->getId()) {
            throw new NotFoundHttpException('Book not found.');
        }
    }

    /**
     * One page of the library, searched, filtered and sorted on the server (BookListQuery, MetadataFilter). Answers
     * {books, books_count, total_count, missing_count}: the books of the page, how many match, how many the library has,
     * how many of them are missing on the disk.
     */
    #[Route('/books/all', name: 'books_all', methods: ['GET'])]
    public function apiBooksAll(
        #[CurrentUser] ?User $user,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST, mapWhenEmpty: true)] BookListQuery $query,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST, mapWhenEmpty: true)] MetadataFilter $metadata,
        BookRepository $bookRepo,
    ): Response
    {
        return $this->json($bookRepo->search($this->getLibrary(), $user, $query, $metadata), context: [
            BookMetadataNormalizer::FILTER_TYPE => BookMetadataNormalizer::FILTER_THUMB,
            'groups' => ['book:list']
        ]);
    }

    /**
     * Every book in no shelf, grouped by its first-level folder (the books at the library root first): each group is
     * a folder that could become a shelf. Answers {groups: [{name, folder, books}], books_count}.
     */
    #[Route('/books/not-in-shelves', name: 'books_not_in_shelves', methods: ['GET'])]
    public function apiBooksNotInShelves(
        BookRepository $bookRepo,
        BookFolderGrouper $grouper,
    ): Response
    {
        $books = $bookRepo->findNotInShelves($this->getLibrary());
        return $this->json([
            'groups' => $grouper->group($books, '/', null),
            'books_count' => count($books),
        ], context: [
            BookMetadataNormalizer::FILTER_TYPE => BookMetadataNormalizer::FILTER_THUMB,
            'groups' => ['book:list']
        ]);
    }

    /**
     * The .epub files of the library that are not registered yet, by path, without the ones that "Add books" still has
     * to do. Each comes with its folder ("/" at the root), size, modification time (RFC 3339, UTC) and the shelf it will
     * join when it is added: the shelf of its first-level folder, as POST /books picks it. 503 when the folder of the
     * library is not there.
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/books/find-new', name: 'books_find_new', methods: ['GET'])]
    public function apiBooksFindNew(BookRepository $bookRepo, BookAddProgress $progress): Response
    {
        if (!$this->getLibrary()->isAvailable()) {
            return $this->libraryUnavailable();
        }
        // Before the registered ones: the worker takes a file off its list after it has registered it
        $queued = array_column($progress->of($this->getLibrary())->get()['work'] ?? [], 'path');
        $known = array_flip([...$queued, ...$bookRepo->getRegisteredPaths($this->getLibrary())]);
        $shelves = [];
        foreach ($this->getLibrary()->getShelves() as $shelf) {
            $shelves[$shelf->getPath()] = ['id' => $shelf->getId(), 'name' => $shelf->getName()];
        }

        $files = [];
        foreach ($this->locator->findEpubs($this->getLibrary()) as $item) {
            $path = '/' . ltrim($item->path(), '/');
            if (isset($known[$path])) {
                continue;
            }
            $segments = explode('/', $path);
            $modified = $item->lastModified();
            $files[] = [
                'path' => $path,
                'folder' => count($segments) > 2 ? implode('/', array_slice($segments, 0, -1)) : '/',
                'file' => end($segments),
                'size' => $item->fileSize(),
                'modified' => $modified === null ? null : (new \DateTimeImmutable('@' . $modified))->format(\DateTimeInterface::RFC3339),
                'shelf' => count($segments) > 2 ? ($shelves['/' . $segments[1]] ?? null) : null,
            ];
        }
        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return $this->json(['files' => $files]);
    }

    private function libraryUnavailable(): Response
    {
        return $this->problem(Response::HTTP_SERVICE_UNAVAILABLE, 'The folder of the library cannot be reached: its disk may not be mounted.');
    }

    /**
     * "Add books": queues the .epub files, which the operations_async worker reads and registers, and answers the state of
     * the operation (BookAdder). What is wrong with a file is in its errors, in the panel. Here only 400 for a path that
     * could leave the library, and 503 when the folder of the library is not there.
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/books', name: 'books_add', methods: ['POST'])]
    public function apiBooksAdd(#[MapRequestPayload] BookAddInput $input, #[CurrentUser] User $user, BookAdder $adder): Response
    {
        if (!$this->getLibrary()->isAvailable()) {
            return $this->libraryUnavailable();
        }
        try {
            return $this->json($adder->start($this->getLibrary(), $input->files, $user), Response::HTTP_ACCEPTED);
        } catch (InvalidBookPathException $e) {
            return $this->problem(Response::HTTP_BAD_REQUEST, $e->getMessage());
        }
    }

    /**
     * "Refresh metadata": queues some books, a shelf or the whole library, whose metadata and cover the operations_async
     * worker reads again from the files, and answers the state of the operation (MetadataRefresher). For a shelf or the
     * whole library it also queues the metadata of the shelves (ShelfMetadataRefresher). 503 when the folder of the
     * library is not there.
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/metadata/refresh', name: 'metadata_refresh', methods: ['POST'])]
    public function apiMetadataRefresh(#[MapRequestPayload] MetadataRefreshInput $input, MetadataRefresher $refresher, ShelfMetadataRefresher $shelfRefresher): Response
    {
        if (!$this->getLibrary()->isAvailable()) {
            return $this->libraryUnavailable();
        }

        $state = $refresher->start($this->getLibrary(), $input->books, $input->shelf);
        if ($input->books === null && $input->shelf !== BookListQuery::SHELF_NONE) {
            $shelfRefresher->start($this->getLibrary(), $input->shelf === null ? null : (int) $input->shelf, $input->replaceLocked);
        }

        return $this->json($state, Response::HTTP_ACCEPTED);
    }

    /**
     * "Check files": looks for the file of every registered book and for the folder of every shelf, only when an admin asks
     * (the lists never look at the disk), and saves which ones are missing (FileChecker). Answers {library_available,
     * missing: [ids of the books]}; when the library cannot be reached no book is reported and nothing changes, since
     * nothing can be said of their files.
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/books/file-status', name: 'books_file_status', methods: ['POST'])]
    public function apiBooksFileStatus(FileChecker $checker): Response
    {
        try {
            $missing = $checker->check($this->getLibrary());
        } catch (LibraryUnavailableException) {
            return $this->json(['library_available' => false, 'missing' => []]);
        }

        return $this->json(['library_available' => true, 'missing' => $missing]);
    }

    /**
     * One book, with `file_status` (BookFileStatus): whether its file can be read now.
     */
    #[Route('/books/{book}', name: 'books_id_get', requirements: ['book' => '\d+'], methods: ['GET'])]
    public function apiBooksIdGet(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->json($book, context: [
            BookMetadataNormalizer::FILTER_TYPE => BookMetadataNormalizer::FILTER_COVER,
            BookNormalizer::FILE_STATUS => $this->locator->status($book),
        ]);
    }

    /**
     * The next volume, which the reader offers at the end of the book: a book as in the lists, or null (NextBookFinder).
     */
    #[Route('/books/{book}/next', name: 'books_id_next', requirements: ['book' => '\d+'], methods: ['GET'])]
    public function apiBooksIdNext(#[MapEntity(message: "Book not found.")] Book $book, NextBookFinder $finder): Response
    {
        return $this->json($finder->find($book), context: [
            BookMetadataNormalizer::FILTER_TYPE => BookMetadataNormalizer::FILTER_THUMB,
            'groups' => ['book:list']
        ]);
    }

    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/books/{book}', name: 'books_id_delete', requirements: ['book' => '\d+'], methods: ['DELETE'])]
    public function apiBooksIdDelete(
        #[MapEntity(message: "Book not found.")] Book $book,
        BookUpdatePublisher                           $publisher,
        CacheManager                                  $cacheManager,
        BookEditor                                    $bookEditor,
    ): Response
    {
        $this->assertBookInLibrary($book);
        $id = $book->getId();
        if ($book->getBookMetadata()?->hasCover()) {
            $cacheManager->remove((string) $id, BookMetadataNormalizer::FILTERS);
        }

        $this->entityManager->remove($book);
        $this->entityManager->flush();
        // The editor session row went with the book (cascade); its working copy is a folder
        $bookEditor->removeWorkingCopy($id);

        $publisher->publish($book, BookUpdatePublisher::REMOVE, $id);

        return $this->json(['id' => $id]);
    }

    #[Route('/books/{book}/cover', name: 'books_id_cover_get', requirements: ['book' => '\d+'], methods: ['GET'])]
    public function apiBooksIdCoverGet(#[MapEntity(message: "Book not found.")] Book $book, BookCoverLoader $bookCoverLoader): Response
    {
        $this->assertBookInLibrary($book);
        try {
            $binary = $bookCoverLoader->find($book->getId());
        } catch (NotLoadableException $e) {
            if ($e->getPrevious() instanceof BookFileNotFoundException) {
                return $this->fileProblem($e->getPrevious());
            }
            throw $this->createNotFoundException("Cover file not found.");
        } catch (\Exception $e) {
            throw new BadRequestHttpException("Unknown error loading cover file.");
        }

        $bag = new ResponseHeaderBag();
        $bag->set('Content-Type', $binary->getMimeType());
        $bag->set('Content-Disposition', $bag->makeDisposition(ResponseHeaderBag::DISPOSITION_INLINE, "cover_{$book->getId()}.{$binary->getFormat()}"));
        $bag->set('X-Content-Type-Options', 'nosniff');

        return new Response($binary->getContent(), 200, $bag);
    }

    #[Route('/books/{book}/mark-{type}', name: 'books_id_mark', requirements: ['book' => '\d+', 'type' => 'read|unread'], methods: ['PUT'])]
    public function apiBooksIdMarkRead(#[CurrentUser] ?User $user, #[MapEntity(message: "Book not found.")] Book $book, string $type): Response
    {
        $progress = $book->getBookProgress($user);
        if (!$progress) {
            if ($type === 'unread') {
                // Unread already
                return $this->json(['id' => $book->getId()]);
            }
            $progress = new BookProgress()->setUser($user);
            $book->addBookProgress($progress);
        }
        $progress->setPosition(null)
            ->setAnchor()
            ->setCurrent(0);
        if ($type === 'read') {
            $progress->setFraction(1);
        }
        if ($type === 'unread') {
            $progress->setFraction(0);
        }
        $this->entityManager->flush();
        return $this->json(['id' => $book->getId()]);
    }

    /**
     * The details of one book (the detail drawer), with `file_status` like GET /books/{book}.
     */
    #[Route('/books/{book}/metadata', name: 'books_id_metadata', requirements: ['book' => '\d+'], methods: ['GET'])]
    public function apiBooksIdMetadata(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->json($book, context: [
            BookMetadataNormalizer::FILTER_TYPE => BookMetadataNormalizer::FILTER_COVER,
            BookNormalizer::FILE_STATUS => $this->locator->status($book),
            'groups' => ['book:metadata']
        ]);
    }

    #[Route('/books/{book}/position', name: 'books_id_position', requirements: ['book' => '\d+'], methods: ['PUT'])]
    public function apiBooksIdPosition(
        #[MapRequestPayload] PositionInput            $input,
        #[CurrentUser] ?User                          $user,
        #[MapEntity(message: "Book not found.")] Book $book
    ): Response {
        $progress = $book->getBookProgress($user);
        if (!$progress) {
            $progress = new BookProgress()->setUser($user);
            $book->addBookProgress($progress);
        }
        $progress->setPosition($input->position)
            ->setCurrent($input->current)
            ->setTotal($input->total)
            ->setFraction($input->fraction)
            ->setAnchor($input->text, $input->prefix, $input->sectionHref);
        if ($input->update) {
            $progress->updateLastRead();
        }
        $this->entityManager->flush();
        return $this->json(['id' => $book->getId()]);
    }

    #[Route('/books/{book}/bookmarks', name: 'books_id_bookmarks_get', requirements: ['book' => '\d+'], methods: ['GET'])]
    public function apiBooksIdBookmarksGet(
        #[CurrentUser] ?User $user,
        #[MapEntity(message: "Book not found.")] Book $book,
        BookBookmarkRepository $bookmarkRepo
    ): Response {
        return $this->json($bookmarkRepo->findByBookAndUser($book, $user), context: [
            'groups' => ['book:bookmark']
        ]);
    }

    #[Route('/books/{book}/bookmarks', name: 'books_id_bookmarks_add', requirements: ['book' => '\d+'], methods: ['POST'])]
    public function apiBooksIdBookmarksAdd(
        #[MapRequestPayload] BookmarkInput            $input,
        #[CurrentUser] ?User                          $user,
        #[MapEntity(message: "Book not found.")] Book $book
    ): Response {
        $bookmark = new BookBookmark()
            ->setUser($user)
            ->setCfi($input->cfi)
            ->setLabel($input->label)
            ->setChapter($input->chapter)
            ->setFraction($input->fraction)
            ->setText($input->text)
            ->setPrefix($input->prefix)
            ->setSuffix($input->suffix)
            ->setSectionHref($input->sectionHref);
        $book->addBookBookmark($bookmark);

        $this->entityManager->flush();

        return $this->json($bookmark, context: ['groups' => ['book:bookmark']]);
    }

    /**
     * The user changes the label; the reader moves a bookmark whose text it found elsewhere, or completes its anchor.
     */
    #[Route('/books/{book}/bookmarks/{bookmark}', name: 'books_id_bookmarks_edit', requirements: ['book' => '\d+', 'bookmark' => '\d+'], methods: ['PUT'])]
    public function apiBooksIdBookmarksEdit(
        #[MapRequestPayload] BookmarkUpdateInput                      $input,
        #[CurrentUser] ?User                                          $user,
        #[MapEntity(message: "Book not found.")] Book                 $book,
        #[MapEntity(message: "Bookmark not found.")] BookBookmark     $bookmark
    ): Response {
        if ($bookmark->getBook()->getId() !== $book->getId() || $bookmark->getUser()->getId() !== $user->getId()) {
            throw $this->createAccessDeniedException();
        }

        if ($input->cfi !== null) {
            $bookmark->setCfi($input->cfi);
        }
        if ($input->fraction !== null) {
            $bookmark->setFraction($input->fraction);
        }
        if ($input->text !== null) {
            $bookmark->setText($input->text);
        }
        if ($input->prefix !== null) {
            $bookmark->setPrefix($input->prefix);
        }
        if ($input->suffix !== null) {
            $bookmark->setSuffix($input->suffix);
        }
        if ($input->sectionHref !== null) {
            $bookmark->setSectionHref($input->sectionHref);
        }
        if ($input->label !== null) {
            $bookmark->setLabel($input->label === '' ? null : $input->label);
        }
        $this->entityManager->flush();

        return $this->json($bookmark, context: ['groups' => ['book:bookmark']]);
    }

    #[Route('/books/{book}/bookmarks/{bookmark}', name: 'books_id_bookmarks_delete', requirements: ['book' => '\d+', 'bookmark' => '\d+'], methods: ['DELETE'])]
    public function apiBooksIdBookmarksDelete(
        #[CurrentUser] ?User $user,
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapEntity(message: "Bookmark not found.")] BookBookmark $bookmark
    ): Response {
        if ($bookmark->getBook()->getId() !== $book->getId() || $bookmark->getUser()->getId() !== $user->getId()) {
            throw $this->createAccessDeniedException();
        }

        $id = $bookmark->getId();
        $this->entityManager->remove($bookmark);
        $this->entityManager->flush();

        return $this->json(['id' => $id]);
    }

    #[Route('/books/{book}/notes', name: 'books_id_notes_get', requirements: ['book' => '\d+'], methods: ['GET'])]
    public function apiBooksIdNotesGet(
        #[CurrentUser] ?User $user,
        #[MapEntity(message: "Book not found.")] Book $book,
        BookNoteRepository $noteRepo
    ): Response {
        return $this->json($noteRepo->findByBookAndUser($book, $user), context: [
            'groups' => ['book:note']
        ]);
    }

    #[Route('/books/{book}/notes', name: 'books_id_notes_add', requirements: ['book' => '\d+'], methods: ['POST'])]
    public function apiBooksIdNotesAdd(
        #[MapRequestPayload] NoteInput                $input,
        #[CurrentUser] ?User                          $user,
        #[MapEntity(message: "Book not found.")] Book $book
    ): Response {
        $note = new BookNote()
            ->setUser($user)
            ->setCfi($input->cfi)
            ->setText($input->text)
            ->setNote($input->note)
            ->setColor($input->color)
            ->setChapter($input->chapter)
            ->setPrefix($input->prefix)
            ->setSuffix($input->suffix)
            ->setSectionHref($input->sectionHref);
        $book->addBookNote($note);

        $this->entityManager->flush();

        return $this->json($note, context: ['groups' => ['book:note']]);
    }

    /**
     * The user changes the comment or the colour; the reader moves a note whose text it found elsewhere, or completes
     * its anchor.
     */
    #[Route('/books/{book}/notes/{note}', name: 'books_id_notes_edit', requirements: ['book' => '\d+', 'note' => '\d+'], methods: ['PUT'])]
    public function apiBooksIdNotesEdit(
        #[MapRequestPayload] NoteUpdateInput                  $input,
        #[CurrentUser] ?User                                  $user,
        #[MapEntity(message: "Book not found.")] Book         $book,
        #[MapEntity(message: "Note not found.")] BookNote     $note
    ): Response {
        if ($note->getBook()->getId() !== $book->getId() || $note->getUser()->getId() !== $user->getId()) {
            throw $this->createAccessDeniedException();
        }

        if ($input->note !== null) {
            $note->setNote($input->note === '' ? null : $input->note);
        }
        if ($input->color !== null) {
            $note->setColor($input->color);
        }
        if ($input->cfi !== null) {
            $note->setCfi($input->cfi);
        }
        if ($input->prefix !== null) {
            $note->setPrefix($input->prefix);
        }
        if ($input->suffix !== null) {
            $note->setSuffix($input->suffix);
        }
        if ($input->sectionHref !== null) {
            $note->setSectionHref($input->sectionHref);
        }
        $this->entityManager->flush();

        return $this->json($note, context: ['groups' => ['book:note']]);
    }

    #[Route('/books/{book}/notes/{note}', name: 'books_id_notes_delete', requirements: ['book' => '\d+', 'note' => '\d+'], methods: ['DELETE'])]
    public function apiBooksIdNotesDelete(
        #[CurrentUser] ?User $user,
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapEntity(message: "Note not found.")] BookNote $note
    ): Response {
        if ($note->getBook()->getId() !== $book->getId() || $note->getUser()->getId() !== $user->getId()) {
            throw $this->createAccessDeniedException();
        }

        $id = $note->getId();
        $this->entityManager->remove($note);
        $this->entityManager->flush();

        return $this->json(['id' => $id]);
    }
}
