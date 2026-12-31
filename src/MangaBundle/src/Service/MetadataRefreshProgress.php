<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Service\Activity\ActivityPublisher;
use App\MangaBundle\Entity\Library;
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
 * @phpstan-type Refresh array{id: string, status: 'queued'|'running'|'completed'|'failed', queued_at: string, started_at: ?string, ended_at: ?string, total: int, processed: int, errors: list<array{series: string, part: ?string, error: string}>, unmatched: list<array{id: int, title: string}>, error: ?string, work: list<Work>}
 *
 * @extends MangaOperationProgress<Refresh>
 */
class MetadataRefreshProgress extends MangaOperationProgress
{
    public function __construct(
        #[Target('manga.scan.cache')]
        CacheItemPoolInterface       $cache,
        private readonly LockFactory $lockFactory,
        ?ActivityPublisher           $activity = null,
    ) {
        parent::__construct($cache, $activity);
    }

    public function of(Library $library): static
    {
        return $this->ofLibrary('metadata', $library);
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
     * @return array<string, mixed>|null the state without the work, for the API
     */
    public function summary(): ?array
    {
        $run = $this->get();

        return $run === null ? null : array_diff_key($run, ['work' => true]);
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

    protected function title(): string
    {
        return 'Refresh metadata';
    }

    /** "12 done, 3 not matched" */
    protected function result(array $run): string
    {
        return $run['processed'] . ' done' . ($run['unmatched'] === [] ? '' : sprintf(', %d not matched', count($run['unmatched'])));
    }

    protected function details(array $run): array
    {
        $library = $this->library()['id'];

        return [
            self::errors($run['errors']),
            self::series('Not matched with a series of MangaBaka (open one to match it)', array_map(static fn (array $series): array => $series + ['library_id' => $library], $run['unmatched'])),
        ];
    }
}
