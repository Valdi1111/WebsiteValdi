<?php

namespace App\GamesBundle\Model\Timeline;

use App\GamesBundle\Entity\TimelineDate;

/**
 * An event or a banner of a game, as a TimelineReaderInterface reads it from its source.
 */
final readonly class TimelineItem
{
    public const string CATEGORY_CHARACTER = 'character';
    public const string CATEGORY_WEAPON = 'weapon';

    /**
     * @param string  $key         Identifies the item in its game and kind, the same at every reading
     * @param string  $name        Name of the event, or the featured items of the banner
     * @param string  $region      Time zone key of the profiles (GameProfileInterface::getParsedTimezone()) it is for,
     *                             empty for every server
     * @param ?string $category    Banners only, one of the CATEGORY_* constants
     * @param ?string $label       What the name does not say, such as "RE-Factor Headhunting"
     * @param ?string $description What the event is about, in the words of its source
     * @param list<array{item_id: ?string, name: string}> $featured Banners only: the items that the icons of the pulls are
     *                                                              found with, by id where the source has the one of the game
     */
    public function __construct(
        public TimelineKind $kind,
        public string $key,
        public string $name,
        public TimelineDate $start,
        public TimelineDate $end,
        public string $region = '',
        public ?string $category = null,
        public ?string $label = null,
        public ?string $imageUrl = null,
        public ?string $description = null,
        public array $featured = [],
    ) {
    }

    public function overlaps(TimelineDate $start, TimelineDate $end): bool
    {
        $utc = new \DateTimeZone('UTC');

        return $this->start->toInstant($utc) < $end->toInstant($utc) && $start->toInstant($utc) < $this->end->toInstant($utc);
    }

    public function withDates(TimelineDate $start, TimelineDate $end): self
    {
        return clone($this, ['start' => $start, 'end' => $end]);
    }

    /**
     * One banner per phase of an irminsul.gg list, named after its featured items. A phase without any is skipped.
     *
     * @param iterable<array{version: string, title: ?string, start: array{at: string, offset: ?int}, end: array{at: string, offset: ?int}, featured: list<array{item_id: ?string, name: string}>}> $phases
     *
     * @return list<self>
     */
    public static function fromPhases(iterable $phases, string $category, string $region = ''): array
    {
        $items = [];
        $seen = [];
        foreach ($phases as $phase) {
            if ($phase['featured'] === []) {
                continue;
            }
            // irminsul.gg can give the same version to two phases (Zenless Zone Zero 1.4.1)
            $count = $seen[$phase['version']] = ($seen[$phase['version']] ?? 0) + 1;

            $items[] = new self(
                kind: TimelineKind::Banner,
                key: sprintf('%s:%s', $category, $phase['version']) . ($count > 1 ? ':' . $count : ''),
                name: implode(', ', array_column($phase['featured'], 'name')),
                start: TimelineDate::fromArray($phase['start']),
                end: TimelineDate::fromArray($phase['end']),
                region: $region,
                category: $category,
                label: $phase['title'],
                featured: $phase['featured'],
            );
        }

        return $items;
    }
}
