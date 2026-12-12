<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookBookmark;
use App\BooksBundle\Entity\BookNote;
use App\BooksBundle\Entity\BookProgress;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Model\Api\BookAddInput;
use App\BooksBundle\Model\Api\BookmarkInput;
use App\BooksBundle\Model\Api\BookmarkUpdateInput;
use App\BooksBundle\Model\Api\NoteInput;
use App\BooksBundle\Model\Api\NoteUpdateInput;
use App\BooksBundle\Model\Api\PositionInput;
use App\BooksBundle\Model\Channel;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\BookBookmarkRepository;
use App\BooksBundle\Repository\BookNoteRepository;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\BookCoverLoader;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\CoreBundle\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemReader;
use League\Flysystem\StorageAttributes;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_USER_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}', name: 'api_libraries_id_', requirements: ['library' => '\d+'], format: 'json')]
class ApiBooksController extends AbstractController
{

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

    protected function getFilesystem(): Filesystem
    {
        return $this->getLibrary()->getFilesystem();
    }

    #[Route('/books/{book}/book.epub', name: 'books_id_epub_extension', requirements: ['book' => '\d+'], methods: ['GET'], priority: 10)]
    #[Route('/books/{book}/epub', name: 'books_id_epub', requirements: ['book' => '\d+'], methods: ['GET'], priority: 10)]
    public function apiEpubId(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        $this->assertBookInLibrary($book);

        return $this->serveEpub((string) $book->getUrl());
    }

    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/epub/{path}', name: 'epub_path', requirements: ['path' => '.*'], methods: ['GET'])]
    public function apiEpubPath(string $path): Response
    {
        return $this->serveEpub(rawurldecode($path));
    }

    /**
     * Serves a file of the library inline, confined to its folder (BookFileLocator), with Range support.
     */
    private function serveEpub(string $relativePath): Response
    {
        $fullPath = $this->locateOrFail($relativePath);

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
     * Absolute path of a file of the current library: 400 for a path that could leave it, 404 when it does not exist.
     */
    private function locateOrFail(string $relativePath): string
    {
        try {
            return $this->locator->locate($this->getLibrary(), $relativePath);
        } catch (InvalidBookPathException $e) {
            throw new BadRequestHttpException($e->getMessage(), $e);
        } catch (BookFileNotFoundException $e) {
            throw new NotFoundHttpException('Epub file not found.', $e);
        }
    }

    /**
     * The {book} of the URL must belong to its {library}.
     */
    private function assertBookInLibrary(Book $book): void
    {
        if ($book->getLibraryId() !== $this->getLibrary()->getId()) {
            throw new NotFoundHttpException('Book not found.');
        }
    }

    #[Route('/books/all', name: 'books_all', methods: ['GET'])]
    public function apiBooksAll(
        Request $req,
        #[CurrentUser] ?User $user,
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, options: ['min_range' => 0])] int $limit,
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, options: ['min_range' => 0])] int $offset,
        BookRepository $bookRepo,
        Authorization $authorization
    ): Response
    {
        $authorization->setCookie($req, [Channel::LIBRARY_ALL]);
        return $this->json($bookRepo->getAll($this->getLibrary(), $user, $limit, $offset), context: [
            BookMetadataNormalizer::FILTER_TYPE => BookMetadataNormalizer::FILTER_THUMB,
            'groups' => ['book:list']
        ]);
    }

    #[Route('/books/not-in-shelves', name: 'books_not_in_shelves', methods: ['GET'])]
    public function apiBooksNotInShelves(
        Request $req,
        #[CurrentUser] ?User $user,
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, options: ['min_range' => 0])] int $limit,
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, options: ['min_range' => 0])] int $offset,
        BookRepository $bookRepo,
        Authorization $authorization
    ): Response
    {
        $authorization->setCookie($req, [Channel::LIBRARY_NOT_IN_SHELVES]);
        return $this->json($bookRepo->getNotInShelves($this->getLibrary(), $user, $limit, $offset), context: [
            BookMetadataNormalizer::FILTER_TYPE => BookMetadataNormalizer::FILTER_THUMB,
            'groups' => ['book:list']
        ]);
    }

    protected function searchFiles(): array
    {
        /** @var FileAttributes[] $items */
        $items = $this->getFilesystem()
            ->listContents("/", FilesystemReader::LIST_DEEP)
            ->filter(function (StorageAttributes $item) {
                return $item->isFile() && pathinfo($item->path(), PATHINFO_EXTENSION) === 'epub';
            })
            ->toArray();
        $files = [];
        foreach ($items as $item) {
            $files[] = "/{$item->path()}";
        }
        return $files;
    }

    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/books/find-new', name: 'books_find_new', methods: ['GET'])]
    public function apiBooksFindNew(BookRepository $bookRepo): Response
    {
        $items = array_diff($this->searchFiles(), $bookRepo->getRegisteredPaths($this->getLibrary()));
        sort($items);
        $res = [];
        foreach ($items as $item) {
            $list = explode('/', $item, 3);
            $folder = '/';
            $file = $list[1];
            if (count($list) === 3) {
                $folder = $list[1];
                $file = $list[2];
            }
            $res[$folder][] = ['path' => $item, 'file' => $file];
        }
        return $this->json($res);
    }

    /**
     * Registers an .epub file of the library: its metadata and cover are read from the file here, and it goes to the
     * shelf of its first folder when there is one.
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/books', name: 'books_add', methods: ['POST'])]
    public function apiBooksAdd(
        #[MapRequestPayload] BookAddInput $input,
        #[CurrentUser] ?User              $user,
        BookRepository                    $bookRepo,
        ShelfRepository                   $shelfRepo,
        BookMetadataUpdater               $metadataUpdater,
        BookUpdatePublisher               $publisher,
    ): Response
    {
        try {
            $url = $this->locator->normalize($input->url);
        } catch (InvalidBookPathException $e) {
            throw new BadRequestHttpException($e->getMessage(), $e);
        }
        $this->locateOrFail($url);
        if ($bookRepo->findOneBy(['library' => $this->getLibrary(), 'url' => $url]) !== null) {
            throw new ConflictHttpException('This file is already in the library.');
        }

        $book = new Book()
            ->setUrl($url)
            ->setLibrary($this->getLibrary());
        $splits = explode('/', $url);
        if (count($splits) > 2) {
            $book->setShelf($shelfRepo->findOneBy(['library' => $this->getLibrary(), 'path' => '/' . $splits[1]]));
        }
        $this->readMetadata($metadataUpdater, $book);
        $book->addBookProgress(new BookProgress()->setUser($user));

        $this->entityManager->persist($book);
        $this->entityManager->flush();

        $publisher->publish($book, BookUpdatePublisher::ADD);

        return $this->json(['id' => $book->getId(), 'shelf_id' => $book->getShelfId()]);
    }

    /**
     * Reads the metadata of the book from its file: 422 when it is not a readable EPUB.
     */
    private function readMetadata(BookMetadataUpdater $metadataUpdater, Book $book, bool $refreshCover = false): void
    {
        try {
            $metadataUpdater->update($book, $refreshCover);
        } catch (InvalidBookPathException $e) {
            throw new BadRequestHttpException($e->getMessage(), $e);
        } catch (BookFileNotFoundException $e) {
            throw new NotFoundHttpException('Epub file not found.', $e);
        } catch (EpubReadException $e) {
            throw new UnprocessableEntityHttpException('The file is not a readable EPUB: ' . $e->getMessage(), $e);
        }
    }

    #[Route('/books/{book}', name: 'books_id_get', requirements: ['book' => '\d+'], methods: ['GET'])]
    public function apiBooksIdGet(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->json($book, context: [
            BookMetadataNormalizer::FILTER_TYPE => BookMetadataNormalizer::FILTER_COVER
        ]);
    }

    /**
     * "Recreate": reads the metadata and the cover of the book from its file again.
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/books/{book}', name: 'books_id_edit', requirements: ['book' => '\d+'], methods: ['PUT'])]
    public function apiBooksIdEdit(
        #[MapEntity(message: "Book not found.")] Book $book,
        BookMetadataUpdater                           $metadataUpdater,
        BookUpdatePublisher                           $publisher,
    ): Response
    {
        $this->assertBookInLibrary($book);
        $this->readMetadata($metadataUpdater, $book, refreshCover: true);
        $this->entityManager->flush();

        $publisher->publish($book, BookUpdatePublisher::RECREATE);

        return $this->json(['id' => $book->getId(), 'shelf_id' => $book->getShelfId()]);
    }

    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/books/{book}', name: 'books_id_delete', requirements: ['book' => '\d+'], methods: ['DELETE'])]
    public function apiBooksIdDelete(
        #[MapEntity(message: "Book not found.")] Book $book,
        BookUpdatePublisher                           $publisher,
        CacheManager                                  $cacheManager,
    ): Response
    {
        $this->assertBookInLibrary($book);
        $id = $book->getId();
        if ($book->getBookMetadata()?->hasCover()) {
            $cacheManager->remove((string) $id);
        }

        $this->entityManager->remove($book);
        $this->entityManager->flush();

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

    #[Route('/books/{book}/metadata', name: 'books_id_metadata', requirements: ['book' => '\d+'], methods: ['GET'])]
    public function apiBooksIdMetadata(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->json($book, context: [
            BookMetadataNormalizer::FILTER_TYPE => BookMetadataNormalizer::FILTER_COVER,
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
     * The reader moves a bookmark whose text it found elsewhere, or completes its anchor.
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
