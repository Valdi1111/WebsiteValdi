<?php

namespace App\KurogamesBundle\Service\Catalog;

use App\GamesBundle\Service\Irminsul\IrminsulPhaseNormalizer;
use App\KurogamesBundle\Entity\KurogamesPull;
use App\KurogamesBundle\KurogamesBundle;
use App\KurogamesBundle\Model\Catalog\WwBannerPhase;
use App\KurogamesBundle\Model\Catalog\WwCatalogItem;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Read side of the Wuthering Waves catalog: resonators and weapons (names, rarity, icons, splash arts) and the
 * phases of the featured banners with their rate-up items.
 *
 * The catalog is stored as a single item in the persistent "kurogames.ww_catalog.cache" pool by
 * kurogames:ww-catalog:update (WwCatalogBuilder: nanoka for the items, irminsul.gg for the banners) and is never
 * built on demand: while it is missing, every lookup answers "unknown".
 *
 * Shape:
 *   built_at, versions: [live, latest] (nanoka data versions the items were read from),
 *   items:  [game id => [name (English), rarity (1-5), type (resonator|weapon), icon, preview]], icon and preview
 *           being paths on the nanoka asset host without extension (see WwNanokaIconResolver), or null,
 *   phases: [resonator|weapon => list of [id, version, title, start, end, up, incomplete]], where start and end
 *           are [at (Y-m-d H:i:s), offset (hours from UTC, null = local time of the player's server)] and "up"
 *           lists the game ids of the 5★ and 4★ rate-up items of every banner running in the phase. "incomplete"
 *           tells that a rate-up name of the source matched no item, so "up" misses at least one item (false
 *           for the catalogs stored before the flag existed).
 *
 * Phase times: a first phase starts at a zoned instant (the version update is simultaneous worldwide), every other
 * limit is a server-local time, so it is a different instant on each server (13 hours between America and Asia).
 * isRateUpIn() and getPhasesIn() take the server timezone of the profile and are exact; isRateUp() and
 * getPhases() do not know the server (see their docblocks).
 *
 * The decoded catalog is memoised until reset(), which the kernel calls between worker messages.
 */
class WwCatalog implements ResetInterface
{
    public const string CACHE_KEY = 'ww_catalog_v1';

    /** Convene banner types ("cardPoolType") with phases; the other types (3-13) have none */
    public const int POOL_FEATURED_RESONATOR = 1;
    public const int POOL_FEATURED_WEAPON = 2;

    public const string TYPE_RESONATOR = KurogamesPull::RESOURCE_TYPE_RESONATOR;
    public const string TYPE_WEAPON = KurogamesPull::RESOURCE_TYPE_WEAPON;

    /** Item type whose phases a banner type follows */
    private const array POOL_CATEGORIES = [
        self::POOL_FEATURED_RESONATOR => self::TYPE_RESONATOR,
        self::POOL_FEATURED_WEAPON => self::TYPE_WEAPON,
    ];

    /**
     * How far around a pull a phase is still considered when the item is not featured at the pull time: an item
     * featured that close is left unknown instead of being called a miss.
     */
    public const int EDGE_TOLERANCE_SECONDS = 12 * 3600;

    /**
     * Server offset getPhases() reads the server-local limits with: Europe, the only server verified live, and
     * within 7 hours of every other one.
     */
    public const string DEFAULT_SERVER_TIMEZONE = '+01:00';

    /** @var array{built_at: ?string, versions: array{live: ?string, latest: ?string}, items: array<int, array{name: string, rarity: int, type: string, icon: ?string, preview: ?string}>, phases: array<string, list<array{id: int, version: string, title: ?string, start: array{at: string, offset: ?int}, end: array{at: string, offset: ?int}, up: list<int>, incomplete: bool}>>}|null */
    private ?array $catalog = null;

    /**
     * Phase limits as timestamps, per item type and server offset (seconds).
     *
     * @var array<string, array<int, list<array{start: int, end: int, up: array<int, true>}>>>
     */
    private array $windows = [];

    /** @var list<int>|null Distinct server offsets (seconds) of the configured regions */
    private ?array $serverOffsets = null;

    /**
     * @param array<string, string> $timezones Region => timezone (kurogames.timezones); the bundle defaults fill the gaps
     */
    public function __construct(
        #[Target('kurogames.ww_catalog.cache')]
        private readonly CacheItemPoolInterface $cache,
        #[Autowire(param: 'kurogames.timezones')]
        private readonly array $timezones = [],
    ) {
    }

    /**
     * Catalog entry of a convene record "resourceId", or null when unknown.
     */
    public function getItem(int $resourceId): ?WwCatalogItem
    {
        $item = $this->all()['items'][$resourceId] ?? null;

        return null === $item ? null : self::toItem($resourceId, $item);
    }

    /**
     * Every catalog entry, by game id.
     *
     * @return list<WwCatalogItem>
     */
    public function getItems(): array
    {
        $items = [];
        foreach ($this->all()['items'] as $id => $item) {
            $items[] = self::toItem($id, $item);
        }

        return $items;
    }

    /**
     * Whether an item pulled on a banner type was a rate-up item of a phase active at that time, when the server
     * of the profile is not known: the answer of isRateUpIn() when every server agrees on it, null otherwise (a
     * pull within the hours in which the servers are on different phases). Prefer isRateUpIn() when the profile
     * region is at hand.
     *
     * @param int                $cardPoolType 1-13
     * @param \DateTimeImmutable $pulledAtUtc  Pull time converted to UTC (see WutheringWavesService::getServerTimezone())
     *
     * @return bool|null null when unknown or not applicable (never a lost 50/50)
     */
    public function isRateUp(int $cardPoolType, int $resourceId, int $rarity, \DateTimeImmutable $pulledAtUtc): ?bool
    {
        $answers = [];
        foreach ($this->serverOffsets() as $offset) {
            $answer = $this->rateUpAt($cardPoolType, $resourceId, $rarity, $pulledAtUtc->getTimestamp(), $offset);
            if (null === $answer) {
                return null;
            }
            $answers[(int) $answer] = true;
        }

        return 1 === count($answers) ? (bool) array_key_first($answers) : null;
    }

    /**
     * Whether an item pulled on a banner type was a rate-up item of a phase active at that time on a server.
     *
     * Only the Featured Resonator (1) and Featured Weapon (2) banners have phases, and only 5★ and 4★ items have
     * rate-ups: anything else is null, as are an item missing from the catalog and a time no phase covers.
     * Otherwise, with the phases of the banner active at the pull time (several can overlap):
     *  - an item of the other type (a weapon on the resonator banner, a resonator on the weapon banner) is never
     *    featured: false;
     *  - an item among their rate-ups: true;
     *  - an item that is not, while the rate-up list of an active phase is incomplete (a name of the source
     *    matched no item): null, since the missing rate-up may be this very item;
     *  - an item that is not, but is a rate-up of a phase running within EDGE_TOLERANCE_SECONDS of the pull: null.
     *    The limits come from a fan site and the game closes for maintenance around the version changes, so near a
     *    limit the phase is not certain, and a miss is only told when no nearby phase features the item;
     *  - any other item: false.
     *
     * @param \DateTimeImmutable $pulledAt   The pull instant, in any timezone. A stored pull time is the wall clock of the
     *                                       server: build the instant from its digits in $serverZone, not from the
     *                                       timezone the value happens to be tagged with
     * @param \DateTimeZone      $serverZone Fixed-offset timezone of the profile's server (WutheringWavesService::getServerTimezone())
     */
    public function isRateUpIn(int $cardPoolType, int $resourceId, int $rarity, \DateTimeImmutable $pulledAt, \DateTimeZone $serverZone): ?bool
    {
        return $this->rateUpAt($cardPoolType, $resourceId, $rarity, $pulledAt->getTimestamp(), $serverZone->getOffset($pulledAt));
    }

    /**
     * Phases of a banner type, oldest first (empty for the banner types without phases). The server-local limits
     * are read in DEFAULT_SERVER_TIMEZONE: use getPhasesIn() for the limits of another server.
     *
     * @return list<WwBannerPhase>
     */
    public function getPhases(int $cardPoolType): array
    {
        return $this->getPhasesIn($cardPoolType, new \DateTimeZone(self::DEFAULT_SERVER_TIMEZONE));
    }

    /**
     * Phases of a banner type with the limits of a server, oldest first, the lowest phase id first on equal starts.
     *
     * @param \DateTimeZone $serverZone Fixed-offset timezone of the profile's server
     *
     * @return list<WwBannerPhase>
     */
    public function getPhasesIn(int $cardPoolType, \DateTimeZone $serverZone): array
    {
        $category = self::POOL_CATEGORIES[$cardPoolType] ?? null;
        if (null === $category) {
            return [];
        }

        $utc = new \DateTimeZone('UTC');
        $phases = [];
        foreach ($this->all()['phases'][$category] as $phase) {
            $start = IrminsulPhaseNormalizer::toInstant($phase['start'], $serverZone)->setTimezone($utc);
            $phases[] = [
                [$start->getTimestamp(), $phase['id']],
                new WwBannerPhase(
                    $phase['version'],
                    $start,
                    IrminsulPhaseNormalizer::toInstant($phase['end'], $serverZone)->setTimezone($utc),
                    $phase['up'],
                    $phase['title'],
                    $phase['incomplete'],
                ),
            ];
        }
        usort($phases, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return array_column($phases, 1);
    }

    public function isLoaded(): bool
    {
        $catalog = $this->all();

        return null !== $catalog['built_at'] && [] !== $catalog['items'];
    }

    public function getBuiltAt(): ?string
    {
        return $this->all()['built_at'];
    }

    /**
     * Whole stored catalog (empty sections when nothing has been built yet).
     *
     * @return array{built_at: ?string, versions: array{live: ?string, latest: ?string}, items: array<int, array{name: string, rarity: int, type: string, icon: ?string, preview: ?string}>, phases: array<string, list<array{id: int, version: string, title: ?string, start: array{at: string, offset: ?int}, end: array{at: string, offset: ?int}, up: list<int>, incomplete: bool}>>}
     */
    public function all(): array
    {
        if (null !== $this->catalog) {
            return $this->catalog;
        }

        $item = $this->cache->getItem(self::CACHE_KEY);
        $stored = $item->isHit() ? $item->get() : null;

        return $this->catalog = self::normalizeCatalog(is_array($stored) ? $stored : []);
    }

    /**
     * Persists a catalog produced by WwCatalogBuilder (without expiry) and refreshes the memo.
     *
     * @param array<string, mixed> $catalog
     */
    public function save(array $catalog): void
    {
        $normalized = self::normalizeCatalog($catalog);

        $item = $this->cache->getItem(self::CACHE_KEY);
        $item->set($normalized);
        $item->expiresAfter(null);
        if (!$this->cache->save($item)) {
            throw new \RuntimeException('The Wuthering Waves catalog could not be written to the cache pool.');
        }

        $this->reset();
        $this->catalog = $normalized;
    }

    public function reset(): void
    {
        $this->catalog = null;
        $this->windows = [];
    }

    private function rateUpAt(int $cardPoolType, int $resourceId, int $rarity, int $at, int $serverOffset): ?bool
    {
        $category = self::POOL_CATEGORIES[$cardPoolType] ?? null;
        if (null === $category || !in_array($rarity, [4, 5], true)) {
            return null;
        }
        $item = $this->all()['items'][$resourceId] ?? null;
        if (null === $item) {
            return null;
        }

        $active = false;
        $nearby = false;
        $incomplete = false;
        foreach ($this->windowsOf($category, $serverOffset) as $window) {
            if ($window['start'] > $at + self::EDGE_TOLERANCE_SECONDS || $window['end'] < $at - self::EDGE_TOLERANCE_SECONDS) {
                continue;
            }

            $featured = isset($window['up'][$resourceId]);
            if ($window['start'] <= $at && $at <= $window['end']) {
                if ($featured && $item['type'] === $category) {
                    return true;
                }
                $active = true;
                $incomplete = $incomplete || $window['incomplete'];
            } elseif ($featured) {
                $nearby = true;
            }
        }

        if (!$active) {
            return null;
        }
        if ($item['type'] !== $category) {
            return false;
        }

        return $nearby || $incomplete ? null : false;
    }

    /**
     * @return list<array{start: int, end: int, up: array<int, true>, incomplete: bool}>
     */
    private function windowsOf(string $category, int $serverOffset): array
    {
        if (isset($this->windows[$category][$serverOffset])) {
            return $this->windows[$category][$serverOffset];
        }

        $windows = [];
        foreach ($this->all()['phases'][$category] as $phase) {
            $windows[] = [
                'start' => self::timestampOf($phase['start'], $serverOffset),
                'end' => self::timestampOf($phase['end'], $serverOffset),
                'up' => array_fill_keys($phase['up'], true),
                'incomplete' => $phase['incomplete'],
            ];
        }

        return $this->windows[$category][$serverOffset] = $windows;
    }

    /**
     * @param array{at: string, offset: ?int} $time
     */
    private static function timestampOf(array $time, int $serverOffset): int
    {
        // Read as UTC, then shifted by the offset of the time (its own, else the one of the server)
        return IrminsulPhaseNormalizer::toInstant(['at' => $time['at'], 'offset' => 0])->getTimestamp()
            - (null !== $time['offset'] ? $time['offset'] * 3600 : $serverOffset);
    }

    /**
     * @return list<int>
     */
    private function serverOffsets(): array
    {
        if (null !== $this->serverOffsets) {
            return $this->serverOffsets;
        }

        $now = new \DateTimeImmutable();
        $offsets = [];
        foreach (array_replace(KurogamesBundle::DEFAULT_TIMEZONES, $this->timezones) as $timezone) {
            try {
                $offsets[new \DateTimeZone((string) $timezone)->getOffset($now)] = true;
            } catch (\Exception) {
                // A timezone PHP cannot read is left out
            }
        }

        return $this->serverOffsets = array_keys($offsets);
    }

    /**
     * @param array{name: string, rarity: int, type: string, icon: ?string, preview: ?string} $item
     */
    private static function toItem(int $id, array $item): WwCatalogItem
    {
        return new WwCatalogItem($id, $item['name'], $item['rarity'], $item['type'], $item['icon'], $item['preview']);
    }

    /**
     * Keeps only well-formed items and phases, so readers can rely on the shape documented above.
     *
     * @param array<string, mixed> $catalog
     *
     * @return array{built_at: ?string, versions: array{live: ?string, latest: ?string}, items: array<int, array{name: string, rarity: int, type: string, icon: ?string, preview: ?string}>, phases: array<string, list<array{id: int, version: string, title: ?string, start: array{at: string, offset: ?int}, end: array{at: string, offset: ?int}, up: list<int>, incomplete: bool}>>}
     */
    private static function normalizeCatalog(array $catalog): array
    {
        $items = [];
        foreach (is_array($catalog['items'] ?? null) ? $catalog['items'] : [] as $id => $item) {
            if (!is_int($id) || !is_array($item) || !is_string($item['name'] ?? null) || '' === $item['name'] || !is_int($item['rarity'] ?? null)
                || !in_array($item['type'] ?? null, [self::TYPE_RESONATOR, self::TYPE_WEAPON], true)) {
                continue;
            }
            $items[$id] = [
                'name' => $item['name'],
                'rarity' => $item['rarity'],
                'type' => $item['type'],
                'icon' => self::stringOrNull($item['icon'] ?? null),
                'preview' => self::stringOrNull($item['preview'] ?? null),
            ];
        }

        $phases = [self::TYPE_RESONATOR => [], self::TYPE_WEAPON => []];
        foreach ($phases as $category => $_) {
            foreach (is_array($catalog['phases'][$category] ?? null) ? $catalog['phases'][$category] : [] as $phase) {
                $start = is_array($phase) ? self::normalizeTime($phase['start'] ?? null) : null;
                $end = is_array($phase) ? self::normalizeTime($phase['end'] ?? null) : null;
                if (null === $start || null === $end) {
                    continue;
                }
                $phases[$category][] = [
                    'id' => is_int($phase['id'] ?? null) ? $phase['id'] : 0,
                    'version' => is_string($phase['version'] ?? null) ? $phase['version'] : '',
                    'title' => self::stringOrNull($phase['title'] ?? null),
                    'start' => $start,
                    'end' => $end,
                    'up' => array_values(array_unique(array_filter(is_array($phase['up'] ?? null) ? $phase['up'] : [], is_int(...)))),
                    // Absent from the catalogs stored before the flag existed
                    'incomplete' => true === ($phase['incomplete'] ?? false),
                ];
            }
        }

        return [
            'built_at' => self::stringOrNull($catalog['built_at'] ?? null),
            'versions' => [
                'live' => self::stringOrNull($catalog['versions']['live'] ?? null),
                'latest' => self::stringOrNull($catalog['versions']['latest'] ?? null),
            ],
            'items' => $items,
            'phases' => $phases,
        ];
    }

    /**
     * @return array{at: string, offset: ?int}|null
     */
    private static function normalizeTime(mixed $time): ?array
    {
        if (!is_array($time) || !is_string($time['at'] ?? null)) {
            return null;
        }

        $time = ['at' => $time['at'], 'offset' => is_int($time['offset'] ?? null) ? $time['offset'] : null];
        try {
            IrminsulPhaseNormalizer::toInstant($time);
        } catch (\Exception) {
            return null;
        }

        return $time;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && '' !== $value ? $value : null;
    }
}
