<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Library;
use App\CoreBundle\Service\Activity\ActivityPublisher;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Lock\LockFactory;

/**
 * The state of an operation that goes through a list of books of a library (BookWorkRunner), with what is left of the
 * list in `work`: of() gives the one to read and write, the service itself is of none.
 *
 * @template Item
 *
 * @phpstan-type Work array{id: string, status: 'queued'|'running'|'completed'|'failed', queued_at: string, started_at: ?string, ended_at: ?string, total: int, processed: int, errors: list<array{path: string, library_id: ?int, shelf_id: ?int, error: string}>, error: ?string, work: list<mixed>}
 *
 * @extends BooksOperationProgress<Work>
 */
abstract class BookWorkProgress extends BooksOperationProgress
{
    public function __construct(
        #[Target('books.operations.cache')]
        CacheItemPoolInterface       $cache,
        private readonly LockFactory $lockFactory,
        ?ActivityPublisher           $activity = null,
    ) {
        parent::__construct($cache, $activity);
    }

    abstract public function of(Library $library): static;

    /** The console command that does it */
    abstract public function command(): string;

    /**
     * Changes the state while nobody else does: a page can add books to a run that the worker goes on with.
     *
     * @param \Closure(?Work): ?Work $change null leaves it as it is
     *
     * @return Work|null
     */
    public function change(\Closure $change): ?array
    {
        $lock = $this->lockFactory->createLock('books.' . $this->key);
        $lock->acquire(true);
        try {
            $run = $change($this->get());

            return $run === null ? null : $this->save($run);
        } finally {
            $lock->release();
        }
    }

    protected function blank(): array
    {
        return ['total' => 0, 'processed' => 0, 'errors' => [], 'error' => null, 'work' => []];
    }

    protected function link(): string
    {
        return "/libraries/{$this->library()['id']}/all";
    }

    protected function details(array $run): array
    {
        return [self::errors($run['errors'])];
    }
}
