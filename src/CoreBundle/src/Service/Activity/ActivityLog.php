<?php

namespace App\CoreBundle\Service\Activity;

use App\CoreBundle\Model\Activity\ActivitySite;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Lock\LockFactory;

/**
 * What the panel of each site shows: the operations that wait or run, and the last run of each one that ended, for a day.
 *
 * It is only for the panel. Whether an operation runs is up to its OperationProgress.
 *
 * @phpstan-type Row array{id: string, key: string, title: string, library: array{id: int, name: string}|null, link: ?string, pages: list<string>, can_stop: bool, status: 'queued'|'running'|'completed'|'failed'|'stopped'|'interrupted', processed: int, total: ?int, in_bytes: bool, errors_count: int, error: ?string, result: ?string, has_details: bool, queued_at: string, started_at: ?string, ended_at: ?string}
 * @phpstan-type Group array{title: string, items: list<array{text: string, link: ?string}>}
 * @phpstan-type Entry array{row: Row, saved_at: string, ttl: int}
 */
class ActivityLog
{
    /** Seconds */
    private const int KEPT_FOR = 86400;
    /** Rows of a site, besides the ones that wait or run */
    private const int MAX_ENDED = 10;
    /** Lines of a group of the details */
    private const int MAX_LINES = 100;

    public function __construct(
        #[Target('core.activity.cache')]
        private readonly CacheItemPoolInterface $cache,
        private readonly LockFactory            $lockFactory,
        private readonly ClockInterface         $clock,
    ) {
    }

    /**
     * @return list<Row> the ones that wait or run, in the order they were queued, then the last ones that ended
     */
    public function find(ActivitySite $site): array
    {
        return array_column($this->settle($this->read($site)), 'row');
    }

    /**
     * @return list<Group>|null null when the run has none, or is not there any more
     */
    public function details(ActivitySite $site, string $id): ?array
    {
        return $this->cache->getItem(self::detailsKey($site, $id))->get();
    }

    /**
     * @param Row         $row
     * @param list<Group> $groups the details, of a run that ended
     * @param int         $ttl    seconds after which a run that is not over, and is not saved again, was interrupted
     *
     * @return bool false when it is left out: its library was deleted
     */
    public function save(ActivitySite $site, array $row, array $groups, int $ttl): bool
    {
        if ($groups !== []) {
            $item = $this->cache->getItem(self::detailsKey($site, $row['id']));
            $this->cache->save($item->set(array_map(self::shorten(...), $groups))->expiresAfter(self::KEPT_FOR));
        }

        return $this->change($site, function (array $entries) use ($site, $row, $ttl): ?array {
            if ($row['library'] !== null && $this->cache->hasItem(self::deletedKey($site, $row['library']['id']))) {
                return null;
            }
            $new = ['row' => $row, 'saved_at' => $this->clock->now()->format(\DATE_ATOM), 'ttl' => $ttl];
            $goesOn = self::isActive($new);
            foreach ($entries as $id => $entry) {
                if ($entry['row']['key'] !== $row['key'] || $id === $row['id']) {
                    continue;
                }
                if (self::isActive($entry)) {
                    // An operation runs once at a time: the worker of the other run was killed
                    $entries[$id] = self::interrupt($entry);
                } elseif (!$goesOn) {
                    // The covers have a run for each file of a conversion: they would push out all the others
                    unset($entries[$id]);
                }
            }

            // One that goes on keeps its place, one that ended is before the others of the same second
            return $goesOn ? array_replace($entries, [$row['id'] => $new]) : [$row['id'] => $new] + $entries;
        });
    }

    /**
     * Asks a run to stop. The worker of one that goes on looks at isStopping(). One that waits is over at once: the worker
     * can be busy for hours with the one before.
     *
     * @return bool false when there is nothing to stop: it is over, or it has no "Stop"
     */
    public function stop(ActivitySite $site, string $id): bool
    {
        $entry = $this->settle($this->read($site))[$id] ?? null;
        if ($entry === null || !self::isActive($entry) || !$entry['row']['can_stop']) {
            return false;
        }
        // Before the look at whether it waits: a worker that starts it after that look finds it
        $this->cache->save($this->cache->getItem(self::stopKey($site, $id))->set(true)->expiresAfter(self::KEPT_FOR));
        $this->change($site, function (array $entries) use ($id): ?array {
            if (($entries[$id]['row']['status'] ?? null) !== 'queued') {
                return null;
            }
            $entries[$id]['row'] = ['status' => 'stopped', 'ended_at' => $this->clock->now()->format(\DATE_ATOM)] + $entries[$id]['row'];

            return $entries;
        });

        return true;
    }

    public function isStopping(ActivitySite $site, string $id): bool
    {
        return $this->cache->hasItem(self::stopKey($site, $id));
    }

    /**
     * For a library that is deleted: what waits for it never ends, and the links lead nowhere. What the worker still saves
     * of it is left out: it can be at work on it.
     */
    public function forgetLibrary(ActivitySite $site, int $library): void
    {
        $this->cache->save($this->cache->getItem(self::deletedKey($site, $library))->set(true)->expiresAfter(self::KEPT_FOR));
        $this->change($site, static fn (array $entries): array => array_filter($entries, static fn (array $entry): bool => ($entry['row']['library']['id'] ?? null) !== $library));
    }

    /**
     * Several processes write it: the worker, and the requests that queue an operation.
     *
     * @param \Closure(array<string, Entry>): ?array<string, Entry> $change null leaves it as it is
     *
     * @return bool whether it was changed
     */
    private function change(ActivitySite $site, \Closure $change): bool
    {
        $lock = $this->lockFactory->createLock('core.activity.' . $site->value);
        $lock->acquire(true);
        try {
            $entries = $change($this->read($site));
            if ($entries !== null) {
                $this->cache->save($this->cache->getItem($site->value)->set($this->settle($entries))->expiresAfter(self::KEPT_FOR));
            }

            return $entries !== null;
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<string, Entry> by the id of the run
     */
    private function read(ActivitySite $site): array
    {
        return $this->cache->getItem($site->value)->get() ?? [];
    }

    /**
     * @param array<string, Entry> $entries
     *
     * @return array<string, Entry> in the order of the panel, without the old ones
     */
    private function settle(array $entries): array
    {
        $now = $this->clock->now()->getTimestamp();
        $active = $ended = [];
        foreach ($entries as $id => $entry) {
            if (self::isActive($entry) && strtotime($entry['saved_at']) + $entry['ttl'] <= $now) {
                $entry = self::interrupt($entry);
            }
            if (self::isActive($entry)) {
                $active[$id] = $entry;
            } elseif (strtotime($entry['row']['ended_at']) + self::KEPT_FOR > $now) {
                $ended[$id] = $entry;
            }
        }
        uasort($ended, static fn (array $a, array $b): int => strtotime($b['row']['ended_at']) <=> strtotime($a['row']['ended_at']));

        return $active + array_slice($ended, 0, self::MAX_ENDED, true);
    }

    /**
     * @param Entry $entry
     */
    private static function isActive(array $entry): bool
    {
        return in_array($entry['row']['status'], ['queued', 'running'], true);
    }

    /**
     * @param Entry $entry
     *
     * @return Entry
     */
    private static function interrupt(array $entry): array
    {
        return ['row' => ['status' => 'interrupted', 'ended_at' => $entry['saved_at']] + $entry['row']] + $entry;
    }

    /**
     * @param Group $group
     *
     * @return Group
     */
    private static function shorten(array $group): array
    {
        $more = count($group['items']) - self::MAX_LINES;
        if ($more > 0) {
            // The last line is this one
            $group['items'] = [...array_slice($group['items'], 0, self::MAX_LINES - 1), ['text' => sprintf('and %d more', $more + 1), 'link' => null]];
        }

        return $group;
    }

    private static function detailsKey(ActivitySite $site, string $id): string
    {
        return "details.$site->value.$id";
    }

    private static function stopKey(ActivitySite $site, string $id): string
    {
        return "stop.$site->value.$id";
    }

    private static function deletedKey(ActivitySite $site, int $library): string
    {
        return "deleted.$site->value.$library";
    }
}
