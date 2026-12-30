<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Service\Live\LivePublisher;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Lock\LockFactory;

/**
 * The state of the last refresh of the metadata of a library, with what is left to do: of() gives the one to read and
 * write, the service itself is of none.
 *
 * `work` is a list of series, in their order: the whole series, or only some of its parts.
 *
 * @phpstan-type Work array{series: int, parts: list<int>, replace_locked: bool}
 * @phpstan-type Refresh array{id: string, status: 'queued'|'running'|'completed'|'failed', total: int, processed: int, errors: list<array{series: string, part: ?string, error: string}>, unmatched: list<array{id: int, title: string}>, error: ?string, work: list<Work>}
 *
 * @extends OperationProgress<Refresh>
 */
class MetadataRefreshProgress extends OperationProgress
{
    public function __construct(
        #[Target('manga.scan.cache')]
        CacheItemPoolInterface       $cache,
        private readonly LockFactory $lockFactory,
        ?LivePublisher               $live = null,
    ) {
        parent::__construct($cache, $live);
    }

    public function of(Library $library): static
    {
        $progress = clone $this;
        $progress->key = 'metadata.' . $library->getId();

        return $progress;
    }

    /**
     * Changes the state while nobody else does: a page can add series to a run that the worker goes on with.
     *
     * @param \Closure(?Refresh): ?Refresh $change null leaves it as it is
     *
     * @return Refresh|null
     */
    public function change(\Closure $change): ?array
    {
        $lock = $this->lockFactory->createLock('manga.' . $this->key);
        $lock->acquire(true);
        try {
            $run = $change($this->get());

            return $run === null ? null : $this->save($run);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<string, mixed>|null the state without the work, for the page
     */
    public function summary(): ?array
    {
        $run = $this->get();

        return $run === null ? null : $this->summaryOf($run);
    }

    protected function summaryOf(array $run): array
    {
        return array_diff_key($run, ['work' => true]);
    }

    protected function blank(): array
    {
        return [
            'total' => 0,
            'processed' => 0,
            'errors' => [],
            'unmatched' => [],
            'error' => null,
            'work' => [],
        ];
    }
}
