<?php

namespace App\BooksBundle\Service\Editor;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookEditSession;
use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\EditorConflictException;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Model\Epub\EpubArchive;
use App\BooksBundle\Model\Epub\EpubEncryption;
use App\BooksBundle\Model\Epub\EpubFontObfuscation;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Repository\BookEditSessionRepository;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\CoverWarmup;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\CoreBundle\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * The EPUB editor of a book (docs: BooksBundle README §6): a working copy of its file on the server
 * (EpubWorkspace), a session row (BookEditSession), and "Save", which rebuilds the .epub from the copy (EpubPacker).
 *
 * A lock per book ("books_editor_{id}") is taken around every operation that changes something (open, write,
 * save, discard, close): a lock cannot span the requests of a whole session, so the session is the row.
 */
class BookEditor
{
    private const string LOCK = 'books_editor_%d';

    /** Largest file served whole from the working copy (the files of a book are small; a video could not be) */
    public const int MAX_SERVED_BYTES = 64 * 1024 * 1024;

    public function __construct(
        private readonly EntityManagerInterface    $entityManager,
        private readonly BookEditSessionRepository $sessions,
        private readonly BookFileLocator           $locator,
        private readonly EpubWorkspace             $workspace,
        private readonly EpubPacker                $packer,
        private readonly EpubPackageReader         $packageReader,
        private readonly EpubTreeBuilder           $treeBuilder,
        private readonly BookMetadataUpdater       $metadataUpdater,
        private readonly BookUpdatePublisher       $publisher,
        private readonly CoverWarmup               $covers,
        private readonly LockFactory               $lockFactory,
        private readonly ?LoggerInterface          $logger = null,
    ) {
    }

    /**
     * Opens the editor on a book: the existing session is taken up again, else the file is extracted into a new
     * working copy. A session row without its folder, or a folder without its row, is set right here.
     *
     * @throws InvalidBookPathException|BookFileNotFoundException when the file of the book cannot be found
     * @throws EpubReadException                                  when it is not a readable zip
     * @throws EditorException                                    DRM, unsafe entry names, a book too large
     */
    public function open(Book $book, ?User $user): array
    {
        return $this->locked($book, function () use ($book, $user): array {
            $session = $this->sessions->findForBook($book);
            if ($session !== null && $this->workspace->exists((int) $book->getId())) {
                return $this->state($book, $session);
            }
            if ($session !== null) {
                // The folder is gone (removed by hand): the session starts again from the file
                $this->entityManager->remove($session);
                $this->entityManager->flush();
            }

            $epubPath = $this->locator->locateBook($book);
            $this->refuseDrm($epubPath);
            $fingerprint = EpubWorkspace::fingerprint($epubPath);
            $copy = $this->workspace->extract($epubPath, (int) $book->getId());

            $session = (new BookEditSession($book, $user))
                ->setSourceFingerprint($fingerprint)
                ->setEntries($copy->getEntries());
            $this->entityManager->persist($session);
            $this->entityManager->flush();

            return $this->state($book, $session);
        });
    }

    /**
     * The state of the session: its files with their group, the modified ones, whether the .epub changed on disk.
     *
     * @throws EditorNotFoundException when the book has no session
     */
    public function getState(Book $book): array
    {
        return $this->locked($book, function () use ($book): array {
            $session = $this->requireSession($book);
            $state = $this->state($book, $session);
            // Every change was undone (contents written back, files renamed back, added files deleted): nothing left
            // to save, and the library cards lose their "unsaved changes" sign
            if ($session->isDirty() && $state['modified_count'] === 0) {
                $session->setDirty(false);
                $this->entityManager->flush();
                $state['dirty'] = false;
                $this->publishQuietly($book, 'state');
            }

            return $state;
        });
    }

    /**
     * Content of a file of the working copy, as it is now. With $deobfuscate (the preview of a single file), an
     * obfuscated font is given de-obfuscated: the browser can then use it; on disk it stays as it is.
     *
     * @return array{path: string, content: string, media_type: string, etag: string, obfuscation: ?string}
     *
     * @throws EditorNotFoundException when the book has no session or no such file
     */
    public function readFile(Book $book, string $path, bool $deobfuscate = false): array
    {
        $session = $this->requireSession($book);
        $copy = $this->workingCopy($book, $session);
        $name = $copy->resolve($path) ?? throw new EditorNotFoundException(sprintf('The book has no file "%s".', $path));
        $size = @filesize($copy->pathOf($name));
        if ($size !== false && $size > self::MAX_SERVED_BYTES) {
            throw new EditorException(sprintf('"%s" is too large to be shown here (%d MB at most).', $name, self::MAX_SERVED_BYTES / 1024 / 1024));
        }
        $content = file_get_contents($copy->pathOf($name));
        if ($content === false) {
            throw new EditorNotFoundException(sprintf('The file "%s" of the working copy is missing.', $name));
        }
        $package = $this->packageOrNull($copy);
        $obfuscation = $this->encryptionOrEmpty($copy)->getObfuscation($name);
        if ($deobfuscate && $obfuscation !== null && $package !== null) {
            $content = EpubFontObfuscation::deobfuscate($content, $obfuscation, $package);
        }

        return [
            'path' => $name,
            'content' => $content,
            'media_type' => EpubTreeBuilder::mediaTypeOf($name, $package),
            'etag' => sha1($content),
            'obfuscation' => $obfuscation,
        ];
    }

    /**
     * Replaces the content of a text file of the working copy, if it is still the one the editor loaded.
     *
     * @param string $ifMatch the ETag the editor loaded the file with
     *
     * @return string the new ETag
     *
     * @throws EditorNotFoundException  when the book has no session or no such file
     * @throws EditorConflictException  when the file changed since (REASON_ETAG)
     * @throws EditorException          when the file is not a text file, or the content is too large
     */
    public function writeFile(Book $book, string $path, string $content, string $ifMatch): string
    {
        return $this->locked($book, function () use ($book, $path, $content, $ifMatch): string {
            $session = $this->requireSession($book);
            $copy = $this->workingCopy($book, $session);
            $name = $copy->resolve($path) ?? throw new EditorNotFoundException(sprintf('The book has no file "%s".', $path));
            if (!EpubTreeBuilder::isTextEntry($name, $this->packageOrNull($copy))) {
                throw new EditorException(sprintf('"%s" is not a text file.', $name));
            }
            if (strlen($content) > EpubArchive::MAX_TEXT_BYTES) {
                throw new EditorException(sprintf('The file is too large (at most %d MB).', EpubArchive::MAX_TEXT_BYTES / 1024 / 1024));
            }
            if ($copy->currentSha1($name) !== $ifMatch) {
                throw new EditorConflictException(EditorConflictException::REASON_ETAG, sprintf('"%s" changed since it was loaded (another tab?).', $name));
            }
            $wasDirty = $session->isDirty();
            $copy->write($name, $content);
            $this->sessions->markDirty($book);
            // The library cards show "unsaved changes" from now on
            if (!$wasDirty) {
                $this->publishQuietly($book, 'write');
            }

            return sha1($content);
        });
    }

    /**
     * A change of the working copy made on the server, over several files at once (Mend, Replace all, a rename with
     * its references, the table of contents...), under the book's lock like a write:
     * - $change gets the working copy and its package (null when the package does not parse), writes through
     *   EpubWorkingCopy::write() (text files only: EpubTreeBuilder::isTextEntry(); EpubText keeps their byte order
     *   mark and line breaks), may add, remove and rename entries (the file operations, README §6.10), and returns
     *   what the caller answers;
     * - the files it wrote come back with their new ETag, so the editor can reload its open tabs (the page flushes
     *   them before asking, see README §6.8), and so do the entries it added, renamed and deleted, so the page can
     *   move or close their tabs;
     * - when it changed the list of entries, the session stores the new list; when it wrote or changed anything the
     *   session is dirty, and the library pages are told once, as for a write.
     *
     * An exception thrown by $change goes through as it is: what was written before it stays written (each file is
     * replaced whole, never half), and is reported by the next state. The list of entries is stored even then, so
     * the session never disagrees with the folder.
     *
     * @template T
     *
     * @param string                                          $operation for the logs ("mend", "replace"...)
     * @param callable(EpubWorkingCopy, ?EpubPackage): T $change
     *
     * @return array{
     *     result: T, changed: list<array{path: string, etag: string}>, added: list<string>,
     *     renamed: list<array{from: string, to: string}>, deleted: list<string>, state: array
     * }
     *
     * @throws EditorNotFoundException when the book has no session
     */
    public function change(Book $book, string $operation, callable $change): array
    {
        return $this->locked($book, function () use ($book, $operation, $change): array {
            $session = $this->requireSession($book);
            $copy = $this->workingCopy($book, $session);
            $wasDirty = $session->isDirty();
            try {
                $result = $change($copy, $this->packageOrNull($copy));
            } finally {
                $this->storeChanges($book, $session, $copy, $wasDirty, $operation);
            }

            $changed = [];
            foreach ($copy->getWrittenNames() as $name) {
                $changed[] = ['path' => $name, 'etag' => (string) $copy->currentSha1($name)];
            }

            return ['result' => $result, 'changed' => $changed] + $copy->getListChangesHere() + ['state' => $this->state($book, $session)];
        });
    }

    /**
     * Reads the working copy without changing it (the problems of the whole book, the matches of a search): $read
     * gets the working copy and its package (null when it does not parse). No lock, as readFile().
     *
     * @template T
     *
     * @param callable(EpubWorkingCopy, ?EpubPackage): T $read
     *
     * @return T
     *
     * @throws EditorNotFoundException when the book has no session
     */
    public function inspect(Book $book, callable $read): mixed
    {
        $copy = $this->workingCopy($book, $this->requireSession($book));

        return $read($copy, $this->packageOrNull($copy));
    }

    /**
     * "Save": rebuilds the .epub from the working copy and puts it in place of the book's file.
     *
     * 1. The .epub must be the one extracted or last saved, unless $overwrite (it was replaced on disk meanwhile).
     *    With nothing changed in the working copy and the file as it was, there is nothing to write.
     * 2. container.xml and the package document of the working copy must still parse: a book whose package is
     *    broken is not saved.
     * 3. The new file is built and checked next to the book, then replaces it. The file it replaces is kept in
     *    "<name>.bak" at the first Save of a session (the book as it was before the editor), and when it was
     *    replaced on disk meanwhile ($overwrite: that version would be lost otherwise).
     * 4. The session takes the new fingerprint and entries, and is no longer dirty: saved first, so that whatever
     *    happens next, the next Save does not report the file as changed on disk.
     * 5. Then the metadata and the cover are read again from the new file (as "Refresh metadata" does), a cover that
     *    changed is made again by the worker (CoverWarmup), and Mercure tells the library pages. A failure there does not
     *    undo the Save: it comes back as a warning.
     *
     * @return array{state: array, warnings: list<string>, saved: bool} saved is false when there was nothing to write
     *
     * @throws EditorNotFoundException|EditorConflictException|EditorException|EpubReadException
     * @throws InvalidBookPathException|BookFileNotFoundException
     */
    public function save(Book $book, bool $overwrite): array
    {
        return $this->locked($book, function () use ($book, $overwrite): array {
            $session = $this->requireSession($book);
            $epubPath = $this->locator->locateBook($book);
            $sourceChanged = EpubWorkspace::fingerprint($epubPath) !== $session->getSourceFingerprint();
            if ($sourceChanged && !$overwrite) {
                throw new EditorConflictException(EditorConflictException::REASON_SOURCE, 'The file of the book changed on disk since it was opened in the editor.');
            }

            $copy = $this->workingCopy($book, $session);
            if (!$sourceChanged && !$copy->hasChanges()) {
                return ['state' => $this->state($book, $session), 'warnings' => ['Nothing to save: the .epub already has every change.'], 'saved' => false];
            }
            try {
                $this->packageReader->read($copy);
            } catch (EpubReadException $e) {
                throw new EditorException('The book cannot be saved, its package is broken: ' . $e->getMessage(), 0, $e);
            }
            // Read before the session takes the snapshot, which has no original names any more
            $renames = $copy->getRenames();
            $entries = $copy->snapshot();
            $temporary = $this->packer->pack($copy, $epubPath);
            $this->packer->replace($temporary, $epubPath, backup: $session->getLastSaved() === null || $sourceChanged);

            $session
                ->setSourceFingerprint(EpubWorkspace::fingerprint($epubPath))
                ->setEntries($entries)
                ->setRemoved([])
                ->setDirty(false)
                ->setLastSaved(new \DateTimeImmutable());
            $this->entityManager->flush();

            $warnings = [];
            // The anchors of the readers follow the files renamed or moved, now that the book has them under their
            // new names (not at the rename: a Discard must leave them as they were)
            if ($renames !== []) {
                try {
                    $this->sessions->renameSectionHrefs($book, $renames);
                } catch (\Throwable $e) {
                    $warnings[] = 'The book was saved, but the bookmarks, notes and reading positions of the renamed files could not follow them: ' . $e->getMessage();
                    $this->logger?->warning('Editor save of book {id}: anchors not renamed: {message}', ['id' => $book->getId(), 'message' => $e->getMessage()]);
                }
            }
            try {
                $this->metadataUpdater->update($book);
                $this->entityManager->flush();
                $this->covers->start($book);
            } catch (\Throwable $e) {
                // The file is saved and the session knows it: nothing here may turn the Save into an error
                $warnings[] = 'The book was saved, but its metadata could not be read again: ' . $e->getMessage();
                $this->logger?->warning('Editor save of book {id}: metadata not read again: {message}', ['id' => $book->getId(), 'message' => $e->getMessage()]);
            }
            $this->publishQuietly($book, 'save');

            return ['state' => $this->state($book, $session), 'warnings' => $warnings, 'saved' => true];
        });
    }

    /**
     * "Discard changes": removes the working copy and the session; the .epub and its .bak stay as they are.
     */
    public function discard(Book $book): void
    {
        $this->locked($book, function () use ($book): void {
            $wasDirty = $this->sessions->findForBook($book)?->isDirty() ?? false;
            $this->removeSession($book);
            if ($wasDirty) {
                $this->publishQuietly($book, 'discard');
            }
        });
    }

    /**
     * "Close": a session with nothing to save is removed (opening again only costs a new extraction); one with
     * changes stays until it is saved or discarded.
     *
     * @return bool whether the session was removed
     */
    public function close(Book $book): bool
    {
        return $this->locked($book, function () use ($book): bool {
            $session = $this->sessions->findForBook($book);
            if ($session === null) {
                $this->workspace->remove((int) $book->getId());

                return true;
            }
            // The files tell, not the flag: a change written back to its original content is nothing to save
            if ($this->workspace->exists((int) $book->getId()) && $this->workingCopy($book, $session)->hasChanges()) {
                return false;
            }
            $this->removeSession($book);

            return true;
        });
    }

    /**
     * Removes the working copy of a book that left the library (its session row went with the book). By id: a
     * removed entity has none after the flush.
     */
    public function removeWorkingCopy(int $bookId): void
    {
        $this->workspace->remove($bookId);
    }

    private function removeSession(Book $book): void
    {
        $this->workspace->remove((int) $book->getId());
        $session = $this->sessions->findForBook($book);
        if ($session !== null) {
            $this->entityManager->remove($session);
            $this->entityManager->flush();
        }
    }

    /**
     * After a change made on the server: a new list of entries goes into the session, and anything written or
     * changed makes it dirty (the library is told at the first change).
     */
    private function storeChanges(Book $book, BookEditSession $session, EpubWorkingCopy $copy, bool $wasDirty, string $operation): void
    {
        $listChanged = $copy->isListChanged();
        if (!$listChanged && $copy->getWrittenNames() === []) {
            return;
        }
        if ($listChanged) {
            $session->setEntries($copy->getEntries())->setRemoved($copy->getRemovedNames())->setDirty(true);
            $this->entityManager->flush();
        } else {
            $this->sessions->markDirty($book);
            // The query does not touch the entity already loaded: the state answered must say dirty
            $session->setDirty(true);
        }
        if (!$wasDirty) {
            $this->publishQuietly($book, $operation);
        }
    }

    /**
     * Tells the library pages that the book changed (its file, or its "unsaved changes" sign). A hub that does not
     * answer never fails the editor's operation.
     */
    private function publishQuietly(Book $book, string $operation): void
    {
        try {
            $this->publisher->publish($book, BookUpdatePublisher::RECREATE);
        } catch (\Throwable $e) {
            $this->logger?->warning('Editor {operation} of book {id}: the Mercure update failed: {message}', ['operation' => $operation, 'id' => $book->getId(), 'message' => $e->getMessage()]);
        }
    }

    private function state(Book $book, BookEditSession $session): array
    {
        $copy = $this->workingCopy($book, $session);
        $package = null;
        $packageError = null;
        try {
            $package = $this->packageReader->read($copy);
        } catch (EpubReadException $e) {
            $packageError = $e->getMessage();
        }
        $modified = $copy->getModifiedNames();
        $files = $this->treeBuilder->build($copy, $package, $this->encryptionOrEmpty($copy), $modified);

        // Size and mtime only: the sha1 of the whole book at every state would cost a lot on the Raspberry Pi. A Save
        // compares the sha1 too
        $sourceChanged = true;
        try {
            $current = EpubWorkspace::fingerprint($this->locator->locateBook($book), withSha1: false);
            $saved = $session->getSourceFingerprint();
            $sourceChanged = $current['size'] !== $saved['size'] || $current['mtime'] !== $saved['mtime'];
        } catch (BookFileNotFoundException|InvalidBookPathException|EpubReadException) {
        }

        return [
            'book_id' => $book->getId(),
            'opened' => $session->getCreated()->format(\DATE_ATOM),
            'opened_by' => $session->getUser()?->getUserIdentifier(),
            'last_saved' => $session->getLastSaved()?->format(\DATE_ATOM),
            'dirty' => $session->isDirty(),
            // Every change a Save would write: files changed, added or renamed, and files deleted
            'modified_count' => $copy->getChangeCount($modified),
            'removed' => $copy->getRemovedNames(),
            'source_changed' => $sourceChanged,
            'opf_path' => $package?->opfPath,
            'version' => $package?->version,
            'package_error' => $packageError,
            'files' => $files,
            'default_folders' => EpubTreeBuilder::defaultFolders($files, $package),
            'without_anchor' => $this->sessions->countWithoutAnchor($book),
        ];
    }

    private function requireSession(Book $book): BookEditSession
    {
        $session = $this->sessions->findForBook($book);
        if ($session === null || !$this->workspace->exists((int) $book->getId())) {
            throw new EditorNotFoundException('The book is not open in the editor.');
        }

        return $session;
    }

    private function workingCopy(Book $book, BookEditSession $session): EpubWorkingCopy
    {
        return $this->workspace->open((int) $book->getId(), $session->getEntries(), $session->getRemoved());
    }

    private function packageOrNull(EpubWorkingCopy $copy): ?EpubPackage
    {
        try {
            return $this->packageReader->read($copy);
        } catch (EpubReadException) {
            return null;
        }
    }

    private function encryptionOrEmpty(EpubWorkingCopy $copy): EpubEncryption
    {
        try {
            return EpubEncryption::read($copy);
        } catch (EpubReadException) {
            return EpubEncryption::none();
        }
    }

    /**
     * @throws EditorException when the book is protected by DRM
     */
    private function refuseDrm(string $epubPath): void
    {
        $archive = EpubArchive::open($epubPath);
        try {
            $drm = EpubEncryption::read($archive)->getDrmEntries();
        } catch (EpubReadException) {
            // An encryption.xml that does not parse: nothing can be told, the editor shows the files as they are
            $drm = [];
        } finally {
            $archive->close();
        }
        if ($drm !== []) {
            throw new EditorException(sprintf('The book is protected by DRM (%d encrypted files): it cannot be edited.', count($drm)));
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    private function locked(Book $book, callable $operation): mixed
    {
        $lock = $this->lockFactory->createLock(sprintf(self::LOCK, $book->getId()), null);
        $lock->acquire(true);
        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }
}
