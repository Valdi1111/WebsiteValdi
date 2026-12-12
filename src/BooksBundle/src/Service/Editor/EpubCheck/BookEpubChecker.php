<?php

namespace App\BooksBundle\Service\Editor\EpubCheck;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubCheckException;
use App\BooksBundle\Exception\EpubCheckUnavailableException;
use App\BooksBundle\Message\RunEpubCheckMessage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\Editor\EpubPacker;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * EPUBCheck on the working copy of a book (README §6.13), as a job of the "books_editor" Messenger queue:
 *
 * - start() (the web request) queues a run, unless one is already queued or running: a double click or a second tab
 *   gets that one. A run that stays queued or running too long (no worker, a worker killed) is stale, and a new one
 *   may replace it.
 * - run() (the worker, RunEpubCheckMessageHandler) takes the run if it is still the book's current one, packs the
 *   working copy as Save would write it (EpubPacker), runs EPUBCheck on that file, and stores the problems.
 * - status() answers the run, and for a finished one whether the working copy changed since the files were checked.
 *
 * What is checked is a packed .epub, not the folder (EPUBCheck's "--mode exp"): EPUBCheck would zip the folder itself
 * (next to it, as "content.epub"), with every file found there (a temporary file of a write in progress, files no
 * longer in the session's entries), its own entry order, and the copy's "mimetype" file as it is. EpubPacker writes
 * what Save writes: "mimetype" first, stored and exact, then the entries of the session in their order.
 *
 * A run never throws: what goes wrong is stored as the run's error, for the editor to show. A working copy discarded
 * during a run ends it without a trace (nobody waits for it any more).
 */
class BookEpubChecker
{
    public const string QUEUED = 'queued';
    public const string RUNNING = 'running';
    public const string DONE = 'done';
    public const string FAILED = 'failed';

    /** A run no worker took within this time is stale (no worker running, the message lost) */
    public const int QUEUED_STALE_AFTER = 900;
    /** A run still "running" this long after it started lost its worker (killed during a restart) */
    public const int RUNNING_STALE_AFTER = JavaEpubCheckRunner::DEFAULT_TIMEOUT + 300;

    /** Two runs of the same book never overlap, whatever the number of workers */
    private const string RUN_LOCK = 'books_editor_epubcheck_%d';
    /** The name EPUBCheck sees: it reports it for the container-level messages */
    public const string EPUB_NAME = 'book.epub';

    public function __construct(
        private readonly BookEditor               $editor,
        private readonly BookRepository           $books,
        private readonly EpubPacker               $packer,
        private readonly EpubCheckRunnerInterface $runner,
        private readonly EpubCheckJobStore        $jobs,
        private readonly EpubCheckProblemMapper   $mapper,
        private readonly MessageBusInterface      $bus,
        private readonly LockFactory              $lockFactory,
        private readonly ClockInterface           $clock,
        private readonly ?LoggerInterface         $logger = null,
    ) {
    }

    /**
     * Queues a run on the working copy of a book, or answers the one already queued or running.
     *
     * @throws EditorNotFoundException       when the book is not open in the editor
     * @throws EpubCheckUnavailableException when EPUBCheck is not installed on the server
     * @throws \RuntimeException             when the run cannot be stored (nothing is queued then)
     */
    public function start(Book $book): array
    {
        return $this->editor->inspect($book, function (EpubWorkingCopy $copy) use ($book): array {
            if (!$this->runner->isAvailable()) {
                throw new EpubCheckUnavailableException('EPUBCheck is not installed on the server.');
            }
            $bookId = (int) $book->getId();
            $now = $this->clock->now();
            $runId = bin2hex(random_bytes(8));
            $queued = false;
            $run = $this->jobs->update($bookId, function (?array $current) use ($now, $runId, &$queued): ?array {
                if ($current !== null && in_array($current['status'], [self::QUEUED, self::RUNNING], true) && !$this->isStale($current, $now)) {
                    return null;
                }
                $queued = true;

                return [
                    'run_id' => $runId,
                    'status' => self::QUEUED,
                    'queued_at' => $now->format(\DATE_ATOM),
                    'started_at' => null,
                    'finished_at' => null,
                    'error' => null,
                    'version' => null,
                    'counts' => null,
                    'problems' => null,
                    'snapshot' => null,
                ];
            });

            // The run is queued only once it is stored: a write that failed (the book's folder not writable, a full
            // disk) dispatches nothing, and the request fails
            if ($queued && $run === null) {
                throw new \RuntimeException('The EPUBCheck run could not be stored.');
            }
            if ($queued) {
                try {
                    $this->bus->dispatch(new RunEpubCheckMessage($bookId, $runId));
                } catch (\Throwable $e) {
                    $this->logger?->error('EPUBCheck of book {id}: the run could not be queued: {message}', ['id' => $bookId, 'message' => $e->getMessage(), 'exception' => $e]);
                    $run = $this->finish($bookId, $runId, self::FAILED, ['error' => 'The run could not be queued: ' . $e->getMessage()]);
                }
            }

            return $this->describe($run, $copy);
        });
    }

    /**
     * The run of a book's working copy: {available, status (none, queued, running, done, failed), queued_at,
     * started_at, finished_at, stale, error, version, counts, problems, changed}.
     *
     * @throws EditorNotFoundException when the book is not open in the editor
     */
    public function status(Book $book): array
    {
        return $this->editor->inspect($book, fn (EpubWorkingCopy $copy): array => $this->describe($this->jobs->read((int) $book->getId()), $copy));
    }

    /**
     * Makes a queued run (the worker). Does nothing when the run is no longer the book's current one (replaced, or
     * already taken), when the book or its working copy is gone.
     */
    public function run(int $bookId, string $runId): void
    {
        $book = $this->books->find($bookId);
        if ($book === null) {
            // The book left the library: its working copy went with it
            return;
        }
        $lock = $this->lockFactory->createLock(sprintf(self::RUN_LOCK, $bookId), null);
        // Another worker running the same book finishes first: its run has a time limit
        $lock->acquire(true);
        try {
            $claimed = false;
            $stored = $this->jobs->update($bookId, function (?array $current) use ($runId, &$claimed): ?array {
                if (($current['run_id'] ?? null) !== $runId || $current['status'] !== self::QUEUED) {
                    return null;
                }
                $claimed = true;

                return ['status' => self::RUNNING, 'started_at' => $this->clock->now()->format(\DATE_ATOM)] + $current;
            });
            // Not claimed when the "running" state could not be stored either (the working copy discarded meanwhile)
            if (!$claimed || $stored === null) {
                return;
            }
            $this->check($book, $runId);
        } finally {
            $lock->release();
        }
    }

    private function check(Book $book, string $runId): void
    {
        $bookId = (int) $book->getId();
        $bookDir = $this->jobs->getBookDir($bookId);
        // A folder per run: a run whose worker was killed may have left its Java running on its own files
        $workDir = sprintf('%s/epubcheck-%s', $bookDir, $runId);
        $filesystem = new Filesystem();
        try {
            // Inside the try: a folder that cannot be removed (a Java left running on it) fails this run, it never
            // leaves it "running"
            $filesystem->remove(glob($bookDir . '/epubcheck-*', \GLOB_ONLYDIR) ?: []);
            $copy = null;
            $snapshot = null;
            $epubPath = $this->editor->inspect($book, function (EpubWorkingCopy $workingCopy) use ($workDir, &$copy, &$snapshot): string {
                $copy = $workingCopy;
                // Before packing: a change written meanwhile then shows as "changed since", never the other way round
                $snapshot = $this->snapshot($workingCopy);

                return $this->pack($workingCopy, $workDir);
            });
            $report = $this->runner->check($epubPath);
            $result = $this->mapper->map($report, $copy, self::EPUB_NAME);
            $this->finish($bookId, $runId, self::DONE, ['version' => $report->version, 'counts' => $result['counts'], 'problems' => $result['problems'], 'snapshot' => $snapshot]);
        } catch (EditorNotFoundException) {
            // The working copy was discarded meanwhile: nobody waits for this run
        } catch (EpubCheckException $e) {
            $this->logger?->warning('EPUBCheck of book {id} failed: {message}', ['id' => $bookId, 'message' => $e->getMessage()]);
            $this->finish($bookId, $runId, self::FAILED, ['error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->logger?->error('EPUBCheck of book {id} could not run: {message}', ['id' => $bookId, 'message' => $e->getMessage(), 'exception' => $e]);
            $this->finish($bookId, $runId, self::FAILED, ['error' => 'EPUBCheck could not be run: ' . $e->getMessage()]);
        } finally {
            $filesystem->remove($workDir);
        }
    }

    /**
     * Stores the end of a run, if it is still the book's current one.
     */
    private function finish(int $bookId, string $runId, string $status, array $values): ?array
    {
        return $this->jobs->update($bookId, function (?array $current) use ($runId, $status, $values): ?array {
            if (($current['run_id'] ?? null) !== $runId) {
                return null;
            }

            return ['status' => $status, 'finished_at' => $this->clock->now()->format(\DATE_ATOM)] + $values + $current;
        });
    }

    /**
     * Packs the working copy into the run's folder, as Save would write it, under the name EPUBCheck sees.
     *
     * @throws EditorNotFoundException when the book's folder is gone (the working copy was discarded)
     * @throws \RuntimeException       when the run's folder cannot be created otherwise (disk full, permissions)
     */
    private function pack(EpubWorkingCopy $copy, string $workDir): string
    {
        // Never "mkdir -p": a book folder that is gone must stay gone
        if (!@mkdir($workDir, 0775) && !is_dir($workDir)) {
            if (!is_dir(dirname($workDir))) {
                throw new EditorNotFoundException('The working copy of the book is gone.');
            }
            // Not a Discard: a failed run the editor shows, and the log tells
            throw new \RuntimeException(sprintf('the folder of the run cannot be created (%s).', error_get_last()['message'] ?? 'unknown error'));
        }
        $epubPath = $workDir . '/' . self::EPUB_NAME;
        $temporary = $this->packer->pack($copy, $epubPath);
        if (!rename($temporary, $epubPath)) {
            @unlink($temporary);
            throw new \RuntimeException('The file to check cannot be written.');
        }

        return $epubPath;
    }

    /**
     * The files of the working copy as the run checks them: name, size, mtime and sha1 of each, and the second the
     * snapshot was taken (filesystem time, as the mtimes).
     *
     * @return array{taken_at: int, entries: list<array{name: string, size: int, mtime: int, sha1: string}>}
     */
    private function snapshot(EpubWorkingCopy $copy): array
    {
        $takenAt = time();
        $entries = [];
        foreach ($copy->getEntries() as $entry) {
            $path = $copy->pathOf($entry['name']);
            clearstatcache(true, $path);
            $stat = @stat($path);
            $entries[] = [
                'name' => $entry['name'],
                'size' => $stat === false ? -1 : $stat['size'],
                'mtime' => $stat === false ? -1 : $stat['mtime'],
                'sha1' => $stat === false ? '' : (string) sha1_file($path),
            ];
        }

        return ['taken_at' => $takenAt, 'entries' => $entries];
    }

    /**
     * Whether the files of the working copy differ from the snapshot of a run. Cheap enough for every status: a file
     * with the size and mtime it had, written before the snapshot's second, is not read. One written in that second
     * may have changed after the snapshot within the same second (mtimes count seconds): its sha1 tells.
     */
    private function changedSince(EpubWorkingCopy $copy, array $snapshot): bool
    {
        $entries = $copy->getEntries();
        if (count($entries) !== count($snapshot['entries'])) {
            return true;
        }
        $names = array_flip(array_column($entries, 'name'));
        foreach ($snapshot['entries'] as $old) {
            if (!isset($names[$old['name']])) {
                return true;
            }
            $path = $copy->pathOf($old['name']);
            clearstatcache(true, $path);
            $stat = @stat($path);
            if ($stat === false || $stat['size'] !== $old['size']) {
                return true;
            }
            if ($stat['mtime'] === $old['mtime'] && $stat['mtime'] < $snapshot['taken_at']) {
                continue;
            }
            if (sha1_file($path) !== $old['sha1']) {
                return true;
            }
        }

        return false;
    }

    private function isStale(array $run, \DateTimeImmutable $now): bool
    {
        $since = match ($run['status']) {
            self::QUEUED => [$run['queued_at'] ?? null, self::QUEUED_STALE_AFTER],
            self::RUNNING => [$run['started_at'] ?? null, self::RUNNING_STALE_AFTER],
            default => null,
        };
        if ($since === null || !is_string($since[0])) {
            return false;
        }

        return $now->getTimestamp() - (new \DateTimeImmutable($since[0]))->getTimestamp() > $since[1];
    }

    private function describe(?array $run, EpubWorkingCopy $copy): array
    {
        $answer = [
            'available' => $this->runner->isAvailable(),
            'status' => 'none',
            'queued_at' => null,
            'started_at' => null,
            'finished_at' => null,
            'stale' => false,
            'error' => null,
            'version' => null,
            'counts' => null,
            'problems' => null,
            'changed' => null,
        ];
        if ($run === null) {
            return $answer;
        }

        return [
            'status' => $run['status'],
            'queued_at' => $run['queued_at'] ?? null,
            'started_at' => $run['started_at'] ?? null,
            'finished_at' => $run['finished_at'] ?? null,
            'stale' => $this->isStale($run, $this->clock->now()),
            'error' => $run['error'] ?? null,
            'version' => $run['version'] ?? null,
            'counts' => $run['counts'] ?? null,
            'problems' => $run['problems'] ?? null,
            'changed' => $run['status'] === self::DONE && is_array($run['snapshot'] ?? null) ? $this->changedSince($copy, $run['snapshot']) : null,
        ] + $answer;
    }
}
