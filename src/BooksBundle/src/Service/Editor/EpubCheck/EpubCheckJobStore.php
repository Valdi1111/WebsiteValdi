<?php

namespace App\BooksBundle\Service\Editor\EpubCheck;

use App\BooksBundle\Service\Editor\EpubWorkspace;
use Symfony\Component\Lock\LockFactory;

/**
 * The EPUBCheck run of a book's working copy (README §6.13), in `{share_dir}/books-editor/{bookId}/epubcheck.json`:
 * next to the working copy's "content" folder, not inside it (it is no file of the book), so it survives a reload of
 * the page and goes away with the working copy (Discard, Close, the book deleted: EpubWorkspace::remove()).
 *
 * One run per book is kept: its id, status, times, error, results, and the snapshot of the files it checked. The web
 * request that starts a run and the worker that makes it both change it, through update(): under a short lock,
 * read, change, then written to a temporary file renamed over the old one, so a reader never sees half of it.
 *
 * Nothing here creates the book's folder: when it is gone, the working copy was discarded, and a run finishing
 * afterwards must not bring a folder back.
 */
class EpubCheckJobStore
{
    private const string FILE = 'epubcheck.json';
    private const string LOCK = 'books_editor_epubcheck_status_%d';

    public function __construct(
        private readonly EpubWorkspace $workspace,
        private readonly LockFactory   $lockFactory,
    ) {
    }

    /**
     * The folder of the book's working copy ("content" is inside), without a trailing slash.
     */
    public function getBookDir(int $bookId): string
    {
        return dirname($this->workspace->getContentDir($bookId));
    }

    /**
     * The run of the book, null when there is none (or it does not read).
     */
    public function read(int $bookId): ?array
    {
        $file = $this->getBookDir($bookId) . '/' . self::FILE;
        clearstatcache(true, $file);
        $json = is_file($file) ? @file_get_contents($file) : false;
        if ($json === false) {
            return null;
        }
        $run = json_decode($json, true);

        return is_array($run) && is_string($run['run_id'] ?? null) && is_string($run['status'] ?? null) ? $run : null;
    }

    /**
     * Changes the run of a book: $update gets the stored one (null when none) and returns the new one, or null to
     * leave it as it is. Nothing is written when the book's folder is gone.
     *
     * @param callable(?array): ?array $update
     *
     * @return ?array the run stored afterwards
     */
    public function update(int $bookId, callable $update): ?array
    {
        $lock = $this->lockFactory->createLock(sprintf(self::LOCK, $bookId), null);
        $lock->acquire(true);
        try {
            $current = $this->read($bookId);
            $new = $update($current);
            if ($new === null) {
                return $current;
            }

            return $this->write($bookId, $new) ? $new : null;
        } finally {
            $lock->release();
        }
    }

    private function write(int $bookId, array $run): bool
    {
        $folder = $this->getBookDir($bookId);
        if (!is_dir($folder)) {
            return false;
        }
        $json = json_encode($run, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
        $temporary = sprintf('%s/.%s.%s.tmp', $folder, self::FILE, bin2hex(random_bytes(4)));
        // The folder may go away in between (a Discard): the write then fails, quietly
        if (@file_put_contents($temporary, $json) !== strlen($json) || !@rename($temporary, $folder . '/' . self::FILE)) {
            @unlink($temporary);

            return false;
        }

        return true;
    }
}
