<?php

namespace App\ElementagamesBundle\Service\Catalog;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds the Silver Palace catalog (shape documented on SpCatalog) from the GraphQL API of sp.everness.info, a fan
 * database read from the game files. One request gives every character and Motive.
 *
 * Images: the square head icon and the splash art of a character, the square icon and the full illustration of a
 * Motive. The API gives the head icon as a game path only ("headIcon"), the other images as URLs.
 *
 * An unreadable answer, or a list without usable entries, throws: the previous catalog stays in place.
 */
class SpCatalogBuilder
{
    /** The limit is far above the number of items (21 characters and 72 Motives in version 1.0): one page is enough */
    private const string QUERY = <<<'GRAPHQL'
        {
          characters(locale: "en", limit: 1000) { id name icon: headIcon preview: portraitUrl }
          motives(locale: "en", limit: 1000) { id name icon: iconUrl preview: artworkUrl }
        }
        GRAPHQL;

    /** Item type of each list of the answer */
    private const array LISTS = [
        'characters' => SpCatalog::TYPE_CHARACTER,
        'motives' => SpCatalog::TYPE_MOTIVE,
    ];

    public function __construct(
        #[Target('elementagames.everness.client')]
        private readonly HttpClientInterface $client,
    ) {
    }

    /**
     * Builds the catalog. The result is not saved: callers persist it with SpCatalog::save().
     *
     * @return array{built_at: string, items: array<int, array{name: string, type: string, icon: ?string, preview: ?string}>}
     *
     * @throws \RuntimeException when the source cannot be read or a list has no usable entry
     */
    public function build(): array
    {
        try {
            $data = $this->client->request('POST', '/api/graphql', ['json' => ['query' => self::QUERY]])->toArray()['data'] ?? null;
        } catch (HttpClientExceptionInterface $e) {
            throw new \RuntimeException(sprintf('sp.everness.info could not be read: %s', $e->getMessage()), 0, $e);
        }

        $items = [];
        foreach (self::LISTS as $list => $type) {
            $count = count($items);
            foreach (is_array($data[$list] ?? null) ? $data[$list] : [] as $entry) {
                $id = filter_var($entry['id'] ?? null, \FILTER_VALIDATE_INT);
                $name = $entry['name'] ?? null;
                if (false === $id || !is_string($name) || '' === trim($name)) {
                    continue;
                }
                $items[$id] = [
                    'name' => trim($name),
                    'type' => $type,
                    'icon' => self::assetPath($entry['icon'] ?? null),
                    'preview' => self::assetPath($entry['preview'] ?? null),
                ];
            }
            if (count($items) === $count) {
                throw new \RuntimeException(sprintf('sp.everness.info returned no usable %s.', $list));
            }
        }

        return ['built_at' => new \DateTimeImmutable()->format(\DateTimeInterface::ATOM), 'items' => $items];
    }

    /**
     * Path of an image under SpCatalog::ASSET_BASE_URL, without extension, from its URL or its game path. Null for
     * anything else, so the site only downloads images from that host.
     */
    private static function assetPath(mixed $image): ?string
    {
        $pattern = sprintf('#^(?:/Game/|%s)([\w-]+(?:/[\w-]+)*)(?:\.webp)?$#D', preg_quote(SpCatalog::ASSET_BASE_URL, '#'));

        return is_string($image) && 1 === preg_match($pattern, $image, $matches) ? $matches[1] : null;
    }
}
