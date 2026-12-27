<?php

namespace App\MangaBundle\Service;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Uuid;

/**
 * The state of the last scan, kept in the cache for the page that asked for it.
 *
 * @phpstan-type Scan array{id: string, status: 'queued'|'running'|'completed'|'failed', total: int, processed: int, added: int, updated: int, missing: int, errors: list<array{series: string, part: ?string, error: string}>, error: ?string}
 */
class ScanProgress
{
    private const string KEY = 'scan';
    private const int TTL = 86400;
    /** A scan that stops without a word (a worker killed) is forgotten: a running one is saved again after each series */
    private const int RUNNING_TTL = 600;

    public function __construct(
        #[Target('manga.scan.cache')]
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * @return Scan|null
     */
    public function get(): ?array
    {
        return $this->cache->getItem(self::KEY)->get();
    }

    /**
     * Whether a scan is waiting or running.
     */
    public function isActive(): bool
    {
        return in_array($this->get()['status'] ?? null, ['queued', 'running'], true);
    }

    /**
     * @return Scan
     */
    public function queue(): array
    {
        return $this->save([
            'id' => Uuid::v4()->toRfc4122(),
            'status' => 'queued',
            'total' => 0,
            'processed' => 0,
            'added' => 0,
            'updated' => 0,
            'missing' => 0,
            'errors' => [],
            'error' => null,
        ]);
    }

    /**
     * The scan that was waiting, or a new one for a scan nobody queued (at night).
     *
     * @return Scan
     */
    public function start(): array
    {
        $scan = $this->get();
        if (($scan['status'] ?? null) !== 'queued') {
            $scan = $this->queue();
        }

        return $this->save(['status' => 'running'] + $scan);
    }

    /**
     * @param Scan $scan
     *
     * @return Scan
     */
    public function save(array $scan): array
    {
        $item = $this->cache->getItem(self::KEY);
        $this->cache->save($item->set($scan)->expiresAfter($scan['status'] === 'running' ? self::RUNNING_TTL : self::TTL));

        return $scan;
    }
}
