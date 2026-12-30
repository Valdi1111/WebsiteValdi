<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Service\Live\LivePublisher;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Uuid;

/**
 * The state of the last run of an operation of the worker: kept in the cache for the pages that are opened meanwhile, and
 * told to the ones that are open (LivePublisher).
 *
 * @template T of array{id: string, status: 'queued'|'running'|'completed'|'failed'}
 */
abstract class OperationProgress
{
    /** Where it is in the cache */
    protected string $key;

    private const int TTL = 86400;
    /** A run that stops without a word (a worker killed) is forgotten: a running one is saved again after each series */
    protected const int RUNNING_TTL = 600;

    public function __construct(
        #[Target('manga.scan.cache')]
        private readonly CacheItemPoolInterface $cache,
        private readonly ?LivePublisher         $live = null,
    ) {
    }

    /**
     * What a run says before it starts, besides its id and its status.
     *
     * @return array<string, mixed>
     */
    abstract protected function blank(): array;

    /**
     * @return T|null
     */
    public function get(): ?array
    {
        return $this->cache->getItem($this->key)->get();
    }

    /**
     * Whether a run is waiting or going on.
     */
    public function isActive(): bool
    {
        return in_array($this->get()['status'] ?? null, ['queued', 'running'], true);
    }

    /**
     * @return T
     */
    public function queue(): array
    {
        return $this->save(['id' => Uuid::v4()->toRfc4122(), 'status' => 'queued'] + $this->blank());
    }

    /**
     * The run that was waiting, or a new one for a run nobody queued (at night).
     *
     * @return T
     */
    public function start(): array
    {
        $run = $this->get();
        if (($run['status'] ?? null) !== 'queued') {
            $run = $this->queue();
        }

        return $this->save(['status' => 'running'] + $run);
    }

    /**
     * @param T $run
     *
     * @return T
     */
    public function save(array $run): array
    {
        $item = $this->cache->getItem($this->key);
        $before = $item->get();
        $this->cache->save($item->set($run)->expiresAfter($run['status'] === 'running' ? static::RUNNING_TTL : self::TTL));
        $this->live?->operation($this->key, $this->summaryOf($run), [$run['id'], $run['status']] === [$before['id'] ?? null, $before['status'] ?? null]);

        return $run;
    }

    /**
     * @param T $run
     *
     * @return array<string, mixed> what the pages get of it
     */
    protected function summaryOf(array $run): array
    {
        return $run;
    }
}
