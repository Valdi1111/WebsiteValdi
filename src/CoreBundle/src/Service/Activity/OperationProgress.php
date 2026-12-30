<?php

namespace App\CoreBundle\Service\Activity;

use App\CoreBundle\Model\Activity\ActivitySite;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Uid\Uuid;

use function Symfony\Component\Clock\now;

/**
 * The state of the last run of an operation of the worker. The cache keeps it for the services: it tells whether a run is
 * waiting or going on, and what a run that takes several messages has done so far. Each save() also puts the run in the
 * panel of the site (ActivityPublisher, see the README of this folder).
 *
 * @template T of array{id: string, status: 'queued'|'running'|'completed'|'failed'|'stopped', queued_at: string, started_at: ?string, ended_at: ?string}
 *
 * @phpstan-import-type Row from ActivityLog
 * @phpstan-import-type Group from ActivityLog
 */
abstract class OperationProgress
{
    /** Where it is in the cache */
    protected string $key;

    private const int TTL = 86400;
    /** A run that stops without a word (a worker killed) is forgotten: a running one is saved again after each step */
    protected const int RUNNING_TTL = 600;

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly ?ActivityPublisher     $activity = null,
    ) {
    }

    /**
     * What a run says before it starts, besides its id, its status and its times. `processed`, `total`, `errors` (a list)
     * and `error` are in the panel; without `total` nobody can know how much there is to do.
     *
     * @return array<string, mixed>
     */
    abstract protected function blank(): array;

    abstract protected function site(): ActivitySite;

    /** What the panel calls it */
    abstract protected function title(): string;

    /**
     * @return array{id: int, name: string}|null null when it is about the whole site
     */
    protected function library(): ?array
    {
        return null;
    }

    /** The page of the site it is about */
    protected function link(): ?string
    {
        return null;
    }

    /**
     * The pages of the site that show something else once it is over, for the ones that are open.
     *
     * @return list<string>
     */
    protected function pages(): array
    {
        return [];
    }

    /** Whether `processed` and `total` are bytes */
    protected function isInBytes(): bool
    {
        return false;
    }

    /** Whether the panel has "Stop" for it. Its worker then looks at ActivityLog::isStopping() */
    protected function canStop(): bool
    {
        return false;
    }

    /**
     * What a run that ended did, in a few words.
     *
     * @param T $run
     */
    protected function result(array $run): ?string
    {
        return null;
    }

    /**
     * What a run that ended leaves to look at, such as its errors. The groups without items are left out.
     *
     * @param T $run
     *
     * @return list<Group>
     */
    protected function details(array $run): array
    {
        return [];
    }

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
     * @return T with the time at which it was queued, started or ended, when this is the first save of it
     */
    public function save(array $run): array
    {
        // Not there in a run that was queued before the panel existed
        $run += ['queued_at' => self::now(), 'started_at' => null, 'ended_at' => null];
        if ($run['status'] === 'running') {
            $run['started_at'] ??= self::now();
        } elseif ($run['status'] !== 'queued') {
            $run['ended_at'] ??= self::now();
        }
        $ttl = $run['status'] === 'running' ? static::RUNNING_TTL : self::TTL;

        $item = $this->cache->getItem($this->key);
        $before = $item->get();
        $this->cache->save($item->set($run)->expiresAfter($ttl));
        $this->tell($run, $ttl, [$run['id'], $run['status']] === [$before['id'] ?? null, $before['status'] ?? null]);

        return $run;
    }

    /**
     * @param T $run
     */
    private function tell(array $run, int $ttl, bool $isStep): void
    {
        if ($this->activity === null) {
            return;
        }
        $isOver = !in_array($run['status'], ['queued', 'running'], true);
        $groups = $isOver ? array_values(array_filter($this->details($run), static fn (array $group): bool => $group['items'] !== [])) : [];
        /** @var Row $row */
        $row = [
            'id' => $run['id'],
            'key' => $this->site()->value . '.' . $this->key,
            'title' => $this->title(),
            'library' => $this->library(),
            'link' => $this->link(),
            'pages' => $this->pages(),
            'can_stop' => $this->canStop(),
            'status' => $run['status'],
            'processed' => $run['processed'] ?? 0,
            'total' => $run['total'] ?? null,
            'in_bytes' => $this->isInBytes(),
            'errors_count' => count($run['errors'] ?? []),
            'error' => $run['error'] ?? null,
            // One that failed before it did anything has only its error
            'result' => $run['status'] === 'completed' || ($isOver && ($run['processed'] ?? 0) > 0) ? $this->result($run) : null,
            'has_details' => $groups !== [],
            'queued_at' => $run['queued_at'],
            'started_at' => $run['started_at'],
            'ended_at' => $run['ended_at'],
        ];
        $this->activity->tell($this->site(), $row, $groups, $ttl, $isStep);
    }

    private static function now(): string
    {
        return now()->format(\DATE_ATOM);
    }
}
