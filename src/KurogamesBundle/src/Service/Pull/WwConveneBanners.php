<?php

namespace App\KurogamesBundle\Service\Pull;

use App\GamesBundle\Model\Game\GachaBannerConfig;
use App\GamesBundle\Model\Game\GachaConfig;
use App\GamesBundle\Model\Game\RarityConfig;
use App\GamesBundle\Model\Game\RarityTierConfig;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Entity\KurogamesPull;
use App\KurogamesBundle\Model\Game\GameInterface;

/**
 * Convene banners of Wuthering Waves: one banner group per card pool type (1-13) of the convene record API.
 *
 * The pity is shared within a card pool type (concurrent featured banners share it), so the type is the banner
 * key of the shared pulls pages. Guaranteed 5-star within 80 convenes on every type but the Beginner Convene (50),
 * guaranteed 4-star or above within 10.
 */
final class WwConveneBanners
{
    public const int FEATURED_RESONATOR = 1;
    public const int FEATURED_WEAPON = 2;
    public const int STANDARD_RESONATOR = 3;
    public const int STANDARD_WEAPON = 4;
    public const int BEGINNER = 5;

    public const int RARITY_S = 5;
    public const int RARITY_A = 4;
    public const int RARITY_B = 3;

    public const int S_MAX_PITY = 80;
    /** First convene with a raised 5-star chance, on every type with the limit of 80 */
    public const int S_SOFT_PITY = 66;
    public const int BEGINNER_S_MAX_PITY = 50;
    public const int A_MAX_PITY = 10;

    public const string PULL_LABEL = 'Convenes';
    public const string PULL_SINGULAR_LABEL = 'Convene';

    /**
     * Card pool type => banner name. The names of the types 8-13 are not verified against the game.
     */
    public const array NAMES = [
        self::FEATURED_RESONATOR => 'Featured Resonator Convene',
        self::FEATURED_WEAPON => 'Featured Weapon Convene',
        self::STANDARD_RESONATOR => 'Standard Resonator Convene',
        self::STANDARD_WEAPON => 'Standard Weapon Convene',
        self::BEGINNER => 'Beginner Convene',
        6 => "Beginner's Choice Convene",
        7 => "Beginner's Choice Convene (Giveback)",
        8 => 'New Journey Resonator Convene',
        9 => 'New Journey Weapon Convene',
        10 => 'Collab Resonator Convene',
        11 => 'Collab Weapon Convene',
        12 => 'Memory Journey Resonator Convene',
        13 => 'Memory Journey Weapon Convene',
    ];

    /** Types whose 5-star is a weapon (a manual S of the banner is a weapon) */
    private const array WEAPON_TYPES = [self::FEATURED_WEAPON, self::STANDARD_WEAPON, 9, 11, 13];

    /** Types listing their phases ("pools") from the catalog */
    public const array PHASED_TYPES = [self::FEATURED_RESONATOR, self::FEATURED_WEAPON];

    /** Types always listed in the overview; the others only once they hold pulls */
    public const array MAIN_TYPES = [self::FEATURED_RESONATOR, self::FEATURED_WEAPON, self::STANDARD_RESONATOR, self::STANDARD_WEAPON];

    /**
     * @return list<int>
     */
    public static function types(): array
    {
        return array_keys(self::NAMES);
    }

    public static function isType(int $cardPoolType): bool
    {
        return isset(self::NAMES[$cardPoolType]);
    }

    /**
     * Card pool type of a banner key of the shared pages ("1".."13"), or null.
     */
    public static function typeOfKey(string $bannerKey): ?int
    {
        $bannerKey = trim($bannerKey);

        return ctype_digit($bannerKey) && self::isType((int) $bannerKey) ? (int) $bannerKey : null;
    }

    public static function getName(int $cardPoolType): string
    {
        return self::NAMES[$cardPoolType] ?? sprintf('Convene %d', $cardPoolType);
    }

    public static function getSMaxPity(int $cardPoolType): int
    {
        return self::BEGINNER === $cardPoolType ? self::BEGINNER_S_MAX_PITY : self::S_MAX_PITY;
    }

    /**
     * Resource type of the 5-star items of a banner type.
     */
    public static function getSResourceType(int $cardPoolType): string
    {
        return \in_array($cardPoolType, self::WEAPON_TYPES, true) ? KurogamesPull::RESOURCE_TYPE_WEAPON : KurogamesPull::RESOURCE_TYPE_RESONATOR;
    }

    /**
     * Banner names by banner key, in type order (shape of the operation tracker).
     *
     * @return array<string, string>
     */
    public static function getNamesByKey(): array
    {
        $names = [];
        foreach (self::NAMES as $type => $name) {
            $names[(string) $type] = $name;
        }

        return $names;
    }

    public static function getGachaConfig(): GachaConfig
    {
        $banners = [];
        foreach (self::NAMES as $type => $name) {
            $banners[] = new GachaBannerConfig((string) $type, $name, [(string) $type], self::getSMaxPity($type), self::A_MAX_PITY, sSoftPity: self::BEGINNER === $type ? null : self::S_SOFT_PITY);
        }

        return new GachaConfig('', $banners);
    }

    /**
     * Banner groups by banner key, in the shape the stats calculator and the shared pages read.
     *
     * @return array<string, array{key: string, name: string, categories: list<string>, s_max_pity: int, s_soft_pity: ?int, a_max_pity: int}>
     */
    public static function getBannerGroups(): array
    {
        $groups = [];
        foreach (self::getGachaConfig()->getBannerGroups('categories') as $key => $group) {
            $groups[(string) $key] = $group;
        }

        return $groups;
    }

    public static function getRarityConfig(): RarityConfig
    {
        return new RarityConfig(
            s: new RarityTierConfig(self::RARITY_S, '5-Star', '5★'),
            a: new RarityTierConfig(self::RARITY_A, '4-Star', '4★'),
            b: new RarityTierConfig(self::RARITY_B, '3-Star', '3★'),
            pullLabel: self::PULL_LABEL,
            pullSingularLabel: self::PULL_SINGULAR_LABEL,
            // Verified on a real history of 1,164 convenes: the 4-star counter restarts on a 5-star
            sResetsAPity: true,
        );
    }

    /**
     * Fixed-offset timezone of the server of a profile: its region, else the region told by its UID; null when
     * neither is known.
     */
    public static function findServerTimezone(GameInterface $gameService, KurogamesGameProfile $profile): ?\DateTimeZone
    {
        foreach ([$profile->getRegion(), $gameService->getRegionForServerId($profile->getServerId()), $gameService->getRegionForUid($profile->getGameUid())] as $region) {
            if (null === $region || '' === $region) {
                continue;
            }
            try {
                return $gameService->getServerTimezone($region);
            } catch (\InvalidArgumentException) {
                // Unknown region key: try the next source
            }
        }

        return null;
    }
}
