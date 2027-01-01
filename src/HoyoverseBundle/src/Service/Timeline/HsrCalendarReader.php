<?php

namespace App\HoyoverseBundle\Service\Timeline;

use App\GamesBundle\Entity\TimelineDate;
use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Service\Timeline\TimelineReaderInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Events and banners of Honkai: Star Rail from the calendar of api.ennead.cc, a copy of the HoYoLAB one that needs no
 * login. It lists the whole version from its first day.
 *
 * Its times are instants of the European server, where the account behind the copy plays: on another server the entries
 * that follow the local time are some hours off.
 *
 * The banners come from here and not from the catalog, because irminsul.gg ended 4.8.2 two days late.
 */
class HsrCalendarReader implements TimelineReaderInterface
{
    private const string PATH = '/mihoyo/starrail/calendar';

    /** Field of the featured items of a banner, by category */
    private const array FEATURED_FIELDS = [
        'characters' => TimelineItem::CATEGORY_CHARACTER,
        'light_cones' => TimelineItem::CATEGORY_WEAPON,
    ];

    private const int FEATURED_RARITY = 5;

    public function __construct(
        #[Target('games.redeemable_codes.client')]
        private readonly HttpClientInterface $client,
    ) {
    }

    public function getProvider(): string
    {
        return 'hoyoverse';
    }

    public function getGame(): string
    {
        return 'hsr';
    }

    public function getKinds(): array
    {
        return [TimelineKind::Event, TimelineKind::Banner];
    }

    public function read(): array
    {
        try {
            $calendar = $this->client->request('GET', self::PATH)->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw new \RuntimeException(sprintf('The calendar of api.ennead.cc could not be read: %s', $e->getMessage()), 0, $e);
        }

        $items = [];
        foreach (self::rows($calendar['events'] ?? null) as $event) {
            $name = is_string($event['name'] ?? null) ? trim($event['name']) : '';
            if ($name !== '') {
                $items[] = new TimelineItem(
                    kind: TimelineKind::Event,
                    key: (string) $event['id'],
                    name: $name,
                    start: TimelineDate::fromTimestamp($event['start_time']),
                    end: TimelineDate::fromTimestamp($event['end_time']),
                    imageUrl: is_string($event['image_url'] ?? null) && str_starts_with($event['image_url'], 'https://') ? $event['image_url'] : null,
                    description: self::describe($event),
                );
            }
        }
        foreach (self::rows($calendar['banners'] ?? null) as $banner) {
            foreach (self::FEATURED_FIELDS as $field => $category) {
                $featured = self::findFeatured($banner[$field] ?? null);
                if ($featured !== []) {
                    $items[] = new TimelineItem(
                        kind: TimelineKind::Banner,
                        key: $category . ':' . $banner['id'],
                        name: implode(', ', array_column($featured, 'name')),
                        start: TimelineDate::fromTimestamp($banner['start_time']),
                        end: TimelineDate::fromTimestamp($banner['end_time']),
                        category: $category,
                        featured: $featured,
                    );
                }
            }
        }

        return $items;
    }

    /**
     * The login events have only their rewards.
     *
     * @param array<string, mixed> $event
     */
    private static function describe(array $event): ?string
    {
        if (is_string($event['description'] ?? null) && trim($event['description']) !== '') {
            return trim($event['description']);
        }

        $rewards = [];
        foreach (is_array($event['rewards'] ?? null) ? $event['rewards'] : [] as $reward) {
            if (is_string($reward['name'] ?? null)) {
                $rewards[] = $reward['name'] . (($reward['amount'] ?? 0) > 0 ? ' x' . $reward['amount'] : '');
            }
        }

        return $rewards !== [] ? 'Rewards: ' . implode(', ', $rewards) : null;
    }

    /**
     * The rows with an id and both times: the calendar writes 0 for a time it does not know.
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(mixed $rows): array
    {
        return array_values(array_filter(is_array($rows) ? $rows : [], static fn (mixed $row): bool => is_array($row)
            && is_int($row['id'] ?? null)
            && is_int($row['start_time'] ?? null) && $row['start_time'] > 0
            && is_int($row['end_time'] ?? null) && $row['end_time'] > $row['start_time']));
    }

    /**
     * @return list<array{item_id: ?string, name: string}>
     */
    private static function findFeatured(mixed $items): array
    {
        $featured = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (is_array($item) && (int) ($item['rarity'] ?? 0) === self::FEATURED_RARITY && is_string($item['name'] ?? null) && trim($item['name']) !== '') {
                $featured[] = ['item_id' => is_int($item['id'] ?? null) ? (string) $item['id'] : null, 'name' => trim($item['name'])];
            }
        }

        return $featured;
    }
}
