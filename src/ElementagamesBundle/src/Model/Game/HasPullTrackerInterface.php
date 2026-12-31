<?php

namespace App\ElementagamesBundle\Model\Game;

use App\GamesBundle\Model\Game\GachaConfig;
use App\GamesBundle\Model\Game\RarityConfig;

/**
 * The game has a pull tracker fed by file imports (exposed to the SPA as `supports_pulls`).
 */
interface HasPullTrackerInterface
{
    /**
     * The banners known in advance (listed on the pulls page even without pulls).
     */
    public function getGachaConfig(): GachaConfig;

    public function getRarityConfig(): RarityConfig;

    /**
     * Unit counted by a banner's pity, plural and singular.
     *
     * @return array{plural: string, singular: string}
     */
    public function getBannerPullLabels(string $bannerKey): array;

    /**
     * Banner groups of a profile: the known banners plus one group per other stored pool id, keyed and ordered by pool
     * id. Each group is a pity group ("categories" holds its pool id) with the "rate_up" flag of its banner and its 5★
     * soft pity ("s_soft_pity", the first pull with a raised chance, null when there is none or it is not known).
     *
     * @param array<array-key, ?string> $storedPools Pool id => banner name of the pools holding pulls
     * @return array<array-key, array{key: string, name: string, categories: list<string>, s_max_pity: int, s_soft_pity: ?int, a_max_pity: int, kind: ?string, rate_up: bool}>
     */
    public function getBannerGroups(array $storedPools = []): array;
}
