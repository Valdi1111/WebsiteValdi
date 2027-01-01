<?php

namespace App\ElementagamesBundle\Service\Catalog;

use App\ElementagamesBundle\Model\Catalog\SpCatalogItem;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Read side of the Silver Palace catalog: the characters and Motives with their icons and artworks.
 *
 * The catalog is stored as a single item in the persistent "elementagames.sp_catalog.cache" pool by
 * elementagames:sp-catalog:update (SpCatalogBuilder) and is never built on demand: while it is missing, no item is
 * known.
 *
 * Shape: built_at, items: [game id => [name (English), type (character|motive), icon, preview]], icon and preview
 * being paths under ASSET_BASE_URL without extension, or null.
 *
 * The decoded catalog is memoised until reset(), which the kernel calls between worker messages.
 */
class SpCatalog implements ResetInterface
{
    public const string CACHE_KEY = 'sp_catalog_v1';

    /** Image host of the source: a game asset "/Game/{path}" is served as "{path}.webp" */
    public const string ASSET_BASE_URL = 'https://api.everness.info/sp/';

    public const string TYPE_CHARACTER = 'character';
    public const string TYPE_MOTIVE = 'motive';

    /**
     * Pull record name => game id, for the characters that the source names differently. Cinderella takes her real
     * name, Ashley, during the story: the source shows that name or hides it.
     */
    private const array ALIASES = ['Cinderella' => 1501];

    /** @var array{built_at: ?string, items: array<int, array{name: string, type: string, icon: ?string, preview: ?string}>}|null */
    private ?array $catalog = null;

    /** @var array<string, int>|null */
    private ?array $idsByName = null;

    public function __construct(
        #[Target('elementagames.sp_catalog.cache')]
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * The item with the name of a pull record (the records have no item id), or null when unknown.
     *
     * Two Motives are called "The Lucidity Mystery", one for each look of the protagonist: the lowest id is returned.
     */
    public function findByName(string $name): ?SpCatalogItem
    {
        $items = $this->all()['items'];
        if (null === $this->idsByName) {
            $this->idsByName = [];
            foreach ($items as $id => $item) {
                $this->idsByName[self::normalizeName($item['name'])] ??= $id;
            }
            foreach (self::ALIASES as $alias => $id) {
                $this->idsByName[self::normalizeName($alias)] ??= $id;
            }
        }

        $name = self::normalizeName($name);
        $id = $this->idsByName[$name] ?? null;
        $item = null === $id ? null : $items[$id] ?? null;

        return null === $item ? null : new SpCatalogItem($id, $item['name'], $item['type'], $item['icon'], $item['preview']);
    }

    /**
     * @return array<string, string> name of each item, also the one that only the pull records have => its type
     */
    public function getNames(): array
    {
        $items = $this->all()['items'];
        $names = array_column($items, 'type', 'name');
        foreach (self::ALIASES as $alias => $id) {
            if (isset($items[$id])) {
                $names[$alias] = $items[$id]['type'];
            }
        }

        return $names;
    }

    /**
     * Whole stored catalog (without items when nothing has been built yet).
     *
     * @return array{built_at: ?string, items: array<int, array{name: string, type: string, icon: ?string, preview: ?string}>}
     */
    public function all(): array
    {
        return $this->catalog ??= $this->cache->getItem(self::CACHE_KEY)->get() ?? ['built_at' => null, 'items' => []];
    }

    /**
     * Persists a catalog produced by SpCatalogBuilder, without expiry.
     *
     * @param array{built_at: string, items: array<int, array{name: string, type: string, icon: ?string, preview: ?string}>} $catalog
     */
    public function save(array $catalog): void
    {
        ksort($catalog['items']);

        $item = $this->cache->getItem(self::CACHE_KEY)->set($catalog)->expiresAfter(null);
        if (!$this->cache->save($item)) {
            throw new \RuntimeException('The Silver Palace catalog could not be written to the cache pool.');
        }

        $this->reset();
    }

    public function reset(): void
    {
        $this->catalog = null;
        $this->idsByName = null;
    }

    private static function normalizeName(string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
