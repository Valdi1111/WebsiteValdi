<?php

namespace App\KurogamesBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\NoticePeriod;
use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Service\Timeline\NoticePeriodParser;
use App\GamesBundle\Service\Timeline\NoticeText;
use App\GamesBundle\Service\Timeline\TimelineReaderInterface;
use App\KurogamesBundle\Service\Catalog\WwCatalog;
use Psr\Clock\ClockInterface;

/**
 * Banners of Wuthering Waves from the stored catalog, which the catalog update of the same morning took from
 * irminsul.gg. It has the next banners too, but its dates can be wrong: the running ones have the dates of their in-game
 * notice, and a banner that follows one of them starts after its end.
 */
class WwBannerReader implements TimelineReaderInterface
{
    private const array CATEGORIES = [
        WwCatalog::TYPE_RESONATOR => TimelineItem::CATEGORY_CHARACTER,
        WwCatalog::TYPE_WEAPON => TimelineItem::CATEGORY_WEAPON,
    ];

    private const int FEATURED_RARITY = 5;

    /** How long an ended banner keeps the dates of its notice: the page no longer shows it after this time */
    private const string KEPT = '-14 days';

    public function __construct(
        private readonly WwCatalog $catalog,
        private readonly WwNoticeClient $client,
        private readonly NoticePeriodParser $parser,
        private readonly ClockInterface $clock,
    ) {
    }

    public function getProvider(): string
    {
        return 'kurogames';
    }

    public function getGame(): string
    {
        return 'ww';
    }

    public function getKinds(): array
    {
        return [TimelineKind::Banner];
    }

    public function read(): array
    {
        ['items' => $catalogItems, 'phases' => $phases] = $this->catalog->all();
        $announced = $this->readNotices();

        $items = [];
        foreach (self::CATEGORIES as $type => $category) {
            array_push($items, ...$this->correct(TimelineItem::fromPhases(array_map(
                static fn (array $phase): array => [...$phase, 'featured' => array_values(array_filter(array_map(
                    static fn (int $id): ?array => ($catalogItems[$id]['rarity'] ?? null) === self::FEATURED_RARITY ? ['item_id' => (string) $id, 'name' => $catalogItems[$id]['name']] : null,
                    $phase['up'],
                )))],
                $phases[$type] ?? [],
            ), $category), $announced));
        }

        return $items;
    }

    /**
     * @param list<TimelineItem>          $banners   in the order of their phases
     * @param array<string, NoticePeriod> $announced by featured item
     *
     * @return list<TimelineItem>
     */
    private function correct(array $banners, array $announced): array
    {
        $now = $this->clock->now();
        $corrected = [];
        $ends = [];
        foreach ($banners as $banner) {
            $period = null;
            foreach (array_column($banner->featured, 'name') as $featured) {
                $candidate = $announced[$featured] ?? null;
                // An item comes back in other banners
                if ($candidate !== null && $banner->overlaps($candidate->start, $candidate->end)) {
                    $period = $candidate;
                    break;
                }
            }

            if ($period !== null) {
                $ends[] = [$banner->end->addSeconds(1), $period->end->addSeconds(1)];
                $corrected[] = $banner->withDates($period->start, $period->end);
            } elseif (!$banner->end->isPast($now) || $banner->end->isPast($now->modify(self::KEPT))) {
                $start = array_find($ends, static fn (array $end): bool => $end[0] == $banner->start)[1] ?? $banner->start;
                $corrected[] = $banner->withDates($start, $banner->end);
            }
            // Else it ended a few days ago, and what was read from its notice stays
        }

        return $corrected;
    }

    /**
     * @return array<string, NoticePeriod> by featured item
     */
    private function readNotices(): array
    {
        ['notices' => $notices, 'versions' => $versions] = $this->client->fetch();

        $periods = [];
        foreach ($notices as ['title' => $title, 'is_banner' => $isBanner, 'lines' => $lines]) {
            if (!$isBanner || !preg_match('/5-Star (?:Resonator|Weapon)s?: (.+?),? (?:and )?4-Star/', implode(' ', $lines), $match)) {
                continue;
            }
            $period = $this->parser->parse(NoticeText::after($lines, 'Duration') ?? '', $title, $versions);
            foreach ($period !== null ? preg_split('/, (?:and )?| and /', $match[1]) : [] as $featured) {
                $periods[$featured] = $period;
            }
        }

        return $periods;
    }
}
