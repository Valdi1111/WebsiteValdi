<?php

namespace App\AnimeBundle\Service;

use App\AnimeBundle\Event\AnimeLibraryGuardReleasedEvent;
use Psr\EventDispatcher\EventDispatcherInterface;
use App\AnimeBundle\Exception\AnimeLibraryBusyException;
use App\AnimeBundle\Exception\AnimeLibraryRecoveryNeededException;
use App\AnimeBundle\Repository\SeasonFolderOperationRepository;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

/**
 * Locks of the anime library (see the bundle README, "Library guard and download locks").
 *
 * - The **guard** (`anime.library`) serializes everything that decides where a file is or which name it has:
 *   creating downloads, starting and finishing a worker run, retries, provider switches, season folder changes.
 *   It is re-entrant inside one process.
 * - A **download lock** (`anime.download.<id>`) is held by the worker for the whole yt-dlp run. yt-dlp inherits it,
 *   so it stays held while yt-dlp writes, even if the worker process dies. It can only be taken or probed while
 *   holding the guard: with flock, probing means taking it for an instant, and doing that outside the guard could
 *   make a worker believe another one is downloading.
 *
 * With the flock store, locks are released by the kernel when every process holding the file descriptor ends.
 *
 * A season folder operation left half done (see SeasonFolderOperation) blocks the library: taking the guard then
 * throws AnimeLibraryRecoveryNeededException, except for the callers that pass $checkPending = false (the recovery
 * itself, a worker recording the result of a run already started, read-only lock probes).
 *
 * When this process releases the guard (the outermost run), AnimeLibraryGuardReleasedEvent is dispatched: the live
 * download events collected holding it are published then, never holding it (see DownloadEventPublisher).
 *
 * Not a readonly class: it keeps the guard state of the current process.
 */
class AnimeLibraryGuard
{
    public const string GUARD_RESOURCE = 'anime.library';
    public const string DOWNLOAD_RESOURCE = 'anime.download.%d';

    /** How long a web request waits for the guard before answering 409 */
    public const float WEB_WAIT_SECONDS = 5.0;

    private int $depth = 0;

    public function __construct(
        private readonly LockFactory                      $lockFactory,
        private readonly ?SeasonFolderOperationRepository $operations = null,
        private readonly ?EventDispatcherInterface        $dispatcher = null,
    ) {
    }

    /**
     * Run $operation holding the guard, waiting as long as needed (workers and commands).
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     * @throws AnimeLibraryRecoveryNeededException when a season folder operation waits for its recovery
     */
    public function run(callable $operation, bool $checkPending = true): mixed
    {
        return $this->execute($operation, null, $checkPending);
    }

    /**
     * Run $operation holding the guard, waiting at most $seconds (web requests).
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     * @throws AnimeLibraryBusyException when the guard stays busy, or a season folder operation waits for its
     *         recovery (AnimeLibraryRecoveryNeededException)
     */
    public function runOrFail(callable $operation, float $seconds = self::WEB_WAIT_SECONDS, bool $checkPending = true): mixed
    {
        return $this->execute($operation, $seconds, $checkPending);
    }

    public function isHeld(): bool
    {
        return $this->depth > 0;
    }

    /**
     * Take the lock of a download for this process, without waiting. Must be called holding the guard.
     *
     * @return SharedLockInterface|null the lock, or null when another process (a worker or a yt-dlp left running) holds it
     */
    public function acquireDownloadLock(int $downloadId): ?SharedLockInterface
    {
        $this->assertHeld();

        $lock = $this->lockFactory->createLock(sprintf(self::DOWNLOAD_RESOURCE, $downloadId), null);

        return $lock->acquire(false) ? $lock : null;
    }

    /**
     * Whether a process holds the lock of a download. Must be called holding the guard.
     *
     * A shared, non-blocking probe: two probes never block each other, and no worker can try to take the lock
     * at the same instant because workers take it holding the guard too.
     */
    public function isDownloadRunning(int $downloadId): bool
    {
        $this->assertHeld();

        $lock = $this->lockFactory->createLock(sprintf(self::DOWNLOAD_RESOURCE, $downloadId), null);
        if (!$lock->acquireRead(false)) {
            return true;
        }
        $lock->release();

        return false;
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function execute(callable $operation, ?float $seconds, bool $checkPending): mixed
    {
        if ($this->depth > 0) {
            $this->depth++;
            try {
                return $operation();
            } finally {
                $this->depth--;
            }
        }

        $lock = $this->lockFactory->createLock(self::GUARD_RESOURCE, null);
        if ($seconds === null) {
            $lock->acquire(true);
        } else {
            // The flock store has no timed wait: poll with non-blocking attempts
            $deadline = microtime(true) + $seconds;
            while (!$lock->acquire(false)) {
                if (microtime(true) >= $deadline) {
                    throw new AnimeLibraryBusyException();
                }
                usleep(100_000);
            }
        }

        $this->depth = 1;
        try {
            if ($checkPending && ($pending = $this->operations?->findPending()) !== null) {
                throw new AnimeLibraryRecoveryNeededException($pending->getId());
            }

            return $operation();
        } finally {
            $this->depth = 0;
            $lock->release();
            $this->released();
        }
    }

    /**
     * Tell the listeners the guard is free (AnimeLibraryGuardReleasedEvent). Never throws: it must not hide the result
     * or the exception of the operation.
     */
    private function released(): void
    {
        try {
            $this->dispatcher?->dispatch(new AnimeLibraryGuardReleasedEvent());
        } catch (\Throwable) {
            // A listener that fails changes nothing for the library
        }
    }

    private function assertHeld(): void
    {
        if ($this->depth === 0) {
            throw new \LogicException('Download locks can only be taken or probed while holding the anime library guard.');
        }
    }
}
