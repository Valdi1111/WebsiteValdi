<?php

namespace App\GamesBundle\Service\Timeline;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Entity\TimelineEntry;
use App\GamesBundle\Model\Profile\GameProfileRef;
use App\GamesBundle\Repository\TimelineEntryRepository;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\GamesBundle\Service\PullItemIconUrlBuilder;
use Psr\Clock\ClockInterface;

/**
 * The timeline of a user: the stored entries of the games of their active profiles, at the time of their servers.
 */
class UserTimeline
{
    /** How long an entry stays after its end */
    private const string PAST = '-14 days';

    public function __construct(
        private readonly GameProfileRegistry $registry,
        private readonly TimelineEntryRepository $repository,
        private readonly PullItemIconUrlBuilder $iconUrlBuilder,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * One element per game and server, in the order of the profiles. Two profiles of a game on the same server give one.
     *
     * @return list<array{key: string, profiles: list<string>, game: string, name: string, region: ?string, icon_url: ?string, entries: list<array{id: ?int, kind: string, category: ?string, name: string, label: ?string, start_at: string, end_at: string, image_url: ?string, description: ?string, featured: list<array{name: string, icon_url: ?string, preview_url: ?string}>}>}>
     */
    public function of(User $user): array
    {
        $timelines = [];
        foreach ($this->registry->findProfilesOf($user) as $profile) {
            $provider = $this->registry->providerOf($profile);
            $game = $provider?->describe($profile);
            if ($game === null) {
                continue;
            }

            $server = $provider->getServerTimezone($profile);
            $key = sprintf('%s:%s:%s', $game->slug, $server->getName(), $profile->getParsedTimezone());
            $timelines[$key] ??= [
                'game' => $game,
                'profile' => $profile,
                'server' => $server,
                'refs' => [],
            ];
            $timelines[$key]['refs'][] = (string) new GameProfileRef($provider->getKey(), $profile->getId());
        }

        $entries = [];
        $now = $this->clock->now();
        foreach ($this->repository->findEndingAfter(array_values(array_unique(array_map(static fn (array $timeline): string => $timeline['game']->slug, $timelines))), $now->modify(self::PAST)) as $entry) {
            $entries[$entry->getGame()][] = $entry;
        }

        $result = [];
        foreach ($timelines as $key => ['game' => $game, 'profile' => $profile, 'server' => $server, 'refs' => $refs]) {
            $own = array_filter(
                $entries[$game->slug] ?? [],
                static fn (TimelineEntry $entry): bool => in_array($entry->getRegion(), ['', $profile->getParsedTimezone()], true),
            );
            $result[] = [
                'key' => $key,
                'profiles' => $refs,
                'game' => $game->slug,
                'name' => $game->name,
                'region' => $profile->getParsedRegion(),
                'icon_url' => $profile->getIconUrl() ?? $profile->getProviderIconUrl(),
                'entries' => array_map(fn (TimelineEntry $entry): array => $this->toArray($entry, $server, $game->gameBiz), array_values($own)),
            ];
        }

        return $result;
    }

    /**
     * @return array{id: ?int, kind: string, category: ?string, name: string, label: ?string, start_at: string, end_at: string, image_url: ?string, description: ?string, featured: list<array{name: string, icon_url: ?string, preview_url: ?string}>}
     */
    private function toArray(TimelineEntry $entry, \DateTimeZone $server, string $gameBiz): array
    {
        $featured = $this->iconUrlBuilder->enrichPullRowsByGameBiz($gameBiz, array_map(
            static fn (array $item): array => [...$item, 'item_type' => $entry->getCategory()],
            $entry->getFeatured(),
        ));

        return [
            'id' => $entry->getId(),
            'kind' => $entry->getKind()->value,
            'category' => $entry->getCategory(),
            'name' => $entry->getName(),
            'label' => $entry->getLabel(),
            'start_at' => $entry->getStart()->toInstant($server)->format(\DateTimeInterface::ATOM),
            'end_at' => $entry->getEnd()->toInstant($server)->format(\DateTimeInterface::ATOM),
            'image_url' => $entry->getImageUrl(),
            'description' => $entry->getDescription(),
            'featured' => array_map(static fn (array $item): array => ['name' => $item['name'], 'icon_url' => $item['icon_url'], 'preview_url' => $item['preview_url']], $featured),
        ];
    }
}
