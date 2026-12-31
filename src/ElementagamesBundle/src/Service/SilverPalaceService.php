<?php

namespace App\ElementagamesBundle\Service;

use App\ElementagamesBundle\Model\Game\GameInterface;
use App\ElementagamesBundle\Model\Game\HasCodeRedeemInterface;
use App\ElementagamesBundle\Model\Game\HasPullTrackerInterface;
use App\GamesBundle\Model\Game\GachaBannerConfig;
use App\GamesBundle\Model\Game\GachaConfig;
use App\GamesBundle\Model\Game\RarityConfig;
use App\GamesBundle\Model\Game\RarityTierConfig;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Target;

#[AutoconfigureTag(name: 'elementagames.game.biz', attributes: ['key' => self::GAME_BIZ])]
#[AutoconfigureTag(name: 'elementagames.game.id', attributes: ['key' => self::GAME_ID])]
class SilverPalaceService implements GameInterface, HasCodeRedeemInterface, HasPullTrackerInterface
{
    public const int GAME_ID = 1;
    public const string GAME_BIZ = 'sp';
    public const string GAME_NAME = 'Silver Palace';
    public const string PASSPORT_APP_ID = 'silver';
    /**
     * Icon of the game: the favicon of the official site, linked like Endfield's (never copied into the project). It is
     * a 68x68 JPEG served as image/x-icon, which browsers show anyway. The profile sync stores it as the profiles' icon.
     */
    public const string GAME_ICON = 'https://silverpalace.elementagames.com/favicon.ico';

    public const int RARITY_5 = 5;
    public const int RARITY_4 = 4;
    public const int RARITY_3 = 3;

    /** Pool ids of the game's records (and of silver-palace-exporter files): one per kind of banner */
    public const string POOL_STANDARD_REPERTOIRE = '1001';
    public const string POOL_STANDARD_MONOLOGUE = '1002';
    public const string POOL_LIMITED_REPERTOIRE = '2001';
    public const string POOL_LIMITED_MONOLOGUE = '3001';
    public const string POOL_DEBUT = '4001';
    /** Records the exporter could not place in a pool */
    public const string POOL_UNKNOWN = 'unknown';

    public const string KIND_DEBUT = 'debut';
    public const string KIND_STANDARD_REPERTOIRE = 'standard_repertoire';
    public const string KIND_STANDARD_MONOLOGUE = 'standard_monologue';
    public const string KIND_LIMITED_REPERTOIRE = 'limited_repertoire';
    public const string KIND_LIMITED_MONOLOGUE = 'limited_monologue';

    /**
     * Banner kinds of the "Revelation" gacha (Repertoire = characters, Monologue = Motives) and their pity limits:
     * "s_max_pity" is the 5★ hard pity, "s_soft_pity" the first pull whose 5★ chance is raised (null when there is none),
     * "rate_up" whether the banner has a featured item.
     *
     * From the game's published drop rates (2026-12-19), which confirm the hard pities the user had checked in game:
     * - standard banners: 0.8% for a 5★, raised on every pull from the 66th (35.8% on the 79th), one guaranteed by the
     *   80th; Standard Repertoire also gives a 5★ character of the player's choice once, after 200 pulls (a selector,
     *   expected outside the records);
     * - banners with a featured item: 0.4% for the featured 5★ and 0.4% for another 5★. Only the featured chance is
     *   raised from the 66th pull (14.4% on the 79th for Motives, 30% on the 99th for characters), and only the featured
     *   item resets it; it is guaranteed by the 80th (Monologue) or 100th (Repertoire) pull. So a 5★ is a 50/50 at the
     *   base rates only: over a whole cycle about 6 in 7 of them are the featured item (1.5% of 1.75%, 1.4% of 1.63%),
     *   and nothing is guaranteed after another 5★ (see SilverPalacePullStatsCalculator);
     * - the count carries over to the next banner of the same kind. A pool id is a tab of the game's records (one per
     *   kind, its records carry the kind's name only), so every rotation of a kind lands in one pool and its count goes
     *   on.
     * The rise between the 66th pull and the last raised one is known only at its two ends, so no per-pull chance is
     * kept. Debut Performance is not in the published rates: it has a hard pity of 50, checked in game, and no soft
     * pity.
     */
    private const array BANNER_KINDS = [
        self::KIND_DEBUT => ['name' => 'Debut Performance', 's_max_pity' => 50, 's_soft_pity' => null, 'rate_up' => false],
        self::KIND_STANDARD_REPERTOIRE => ['name' => 'Standard Repertoire', 's_max_pity' => 80, 's_soft_pity' => 66, 'rate_up' => false],
        self::KIND_STANDARD_MONOLOGUE => ['name' => 'Standard Monologue', 's_max_pity' => 80, 's_soft_pity' => 66, 'rate_up' => false],
        self::KIND_LIMITED_REPERTOIRE => ['name' => 'Limited-Time Repertoire', 's_max_pity' => 100, 's_soft_pity' => 66, 'rate_up' => true],
        self::KIND_LIMITED_MONOLOGUE => ['name' => 'Limited-Time Monologue', 's_max_pity' => 80, 's_soft_pity' => 66, 'rate_up' => true],
    ];

    /**
     * Kind of each known pool id: the banner names are the game's own (its records' pool_type_name). 1001, 1002, 2001
     * and 3001 are the tabs of the game's "Revelation Records" (seen in a real export, 2026-12-18); 4001 comes from the
     * exporter's description, as the Debut Performance tab is no longer shown once its 50 pulls are done (reported by
     * the user). Another pool id gets its kind from its records' name (see resolveBannerKind()).
     */
    private const array POOL_KINDS = [
        self::POOL_STANDARD_REPERTOIRE => self::KIND_STANDARD_REPERTOIRE,
        self::POOL_STANDARD_MONOLOGUE => self::KIND_STANDARD_MONOLOGUE,
        self::POOL_LIMITED_REPERTOIRE => self::KIND_LIMITED_REPERTOIRE,
        self::POOL_LIMITED_MONOLOGUE => self::KIND_LIMITED_MONOLOGUE,
        self::POOL_DEBUT => self::KIND_DEBUT,
    ];

    /**
     * Known pools listed on the pulls page even without pulls: the tabs every player has. The Debut Performance pool is
     * listed only once it has pulls.
     */
    private const array LISTED_POOLS = [
        self::POOL_STANDARD_REPERTOIRE,
        self::POOL_STANDARD_MONOLOGUE,
        self::POOL_LIMITED_REPERTOIRE,
        self::POOL_LIMITED_MONOLOGUE,
    ];

    /** Limits of a pool of unknown kind (UNVERIFIED, the usual values) */
    private const int DEFAULT_S_MAX_PITY = 80;
    /** 4★ guarantee: one 4★ or better every 10 pulls (108 real pulls: never more than 10 apart, five times exactly 10) */
    private const int A_MAX_PITY = 10;

    /**
     * Known server ids => region code. Europe (978) is verified on a real account, Asia (976) comes from the community
     * exporter; other servers are recognized from their English name.
     */
    private const array SERVER_IDS = [
        '976' => 'ASIA',
        '978' => 'EU',
    ];

    /**
     * English server name (lowercase) => region code.
     */
    private const array SERVER_NAMES = [
        'asia' => 'ASIA',
        'europe' => 'EU',
        'america' => 'NA',
        'north america' => 'NA',
        'americas' => 'NA',
        'japan' => 'JP',
        'korea' => 'KR',
        'sea' => 'SEA',
        'southeast asia' => 'SEA',
        'tw/hk/mo' => 'TW',
        'taiwan' => 'TW',
    ];

    /**
     * Display timezone of each region: fixed offsets without DST, as for the other gacha servers. The pull times of a
     * Europe role matched the user's own clock in December 2026 (UTC+1); whether they follow daylight saving time is not
     * known yet, and the other regions are not verified. The code redemption history has its own clock, UTC+8 for every
     * region (see GiftRedemption::TIMEZONE).
     */
    private const array TIMEZONES = [
        'ASIA' => 'Etc/GMT-8',
        'EU' => 'Etc/GMT-1',
        'NA' => 'Etc/GMT+5',
        'JP' => 'Etc/GMT-9',
        'KR' => 'Etc/GMT-9',
        'SEA' => 'Etc/GMT-8',
        'TW' => 'Etc/GMT-8',
    ];

    public function __construct(
        #[Target('elementagames.sp')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getGameBiz(): string
    {
        return self::GAME_BIZ;
    }

    public static function getGameId(): int
    {
        return self::GAME_ID;
    }

    public static function getPassportAppId(): string
    {
        return self::PASSPORT_APP_ID;
    }

    public function getGameName(): string
    {
        return self::GAME_NAME;
    }

    public function getIcon(): ?string
    {
        return self::GAME_ICON;
    }

    public function getLogger(): LoggerInterface
    {
        return $this->logger;
    }

    public function getRegionForServer(?string $serverId, ?string $serverName = null): ?string
    {
        return self::SERVER_IDS[(string) $serverId]
            ?? self::SERVER_NAMES[mb_strtolower(trim((string) $serverName))]
            ?? null;
    }

    public function getTimezoneForRegion(?string $region): string
    {
        return self::TIMEZONES[(string) $region] ?? 'UTC';
    }

    public function getGachaConfig(): GachaConfig
    {
        $banners = [];
        foreach (self::LISTED_POOLS as $poolId) {
            $kind = self::POOL_KINDS[$poolId];
            $banners[] = new GachaBannerConfig($poolId, self::BANNER_KINDS[$kind]['name'], [$poolId], self::BANNER_KINDS[$kind]['s_max_pity'], self::A_MAX_PITY, sSoftPity: self::BANNER_KINDS[$kind]['s_soft_pity']);
        }

        return new GachaConfig('', $banners);
    }

    public function getRarityConfig(): RarityConfig
    {
        return new RarityConfig(
            s: new RarityTierConfig(self::RARITY_5, '5-Star', '5★'),
            a: new RarityTierConfig(self::RARITY_4, '4-Star', '4★'),
            b: new RarityTierConfig(self::RARITY_3, '3-Star', '3★'),
            // The gacha is called "Revelation" in the game
            pullLabel: 'Revelations',
            pullSingularLabel: 'Revelation',
            // UNVERIFIED, the usual rule
            sResetsAPity: true,
        );
    }

    public function getBannerPullLabels(string $bannerKey): array
    {
        return ['plural' => 'Revelations', 'singular' => 'Revelation'];
    }

    public function getBannerGroups(array $storedPools = []): array
    {
        $names = [];
        foreach (self::LISTED_POOLS as $poolId) {
            $names[$poolId] = null;
        }
        foreach ($storedPools as $poolId => $name) {
            $poolId = (string) $poolId;
            // A known pool keeps its configured name; another one takes the latest name of its records
            $names[$poolId] = isset(self::POOL_KINDS[$poolId]) ? null : $name;
        }

        // Numeric pool ids in their numeric order, "unknown" and other non-numeric ids last
        $poolIds = array_map('strval', array_keys($names));
        usort($poolIds, static fn (string $a, string $b): int => [!ctype_digit($a), strlen($a), $a] <=> [!ctype_digit($b), strlen($b), $b]);

        $groups = [];
        foreach ($poolIds as $poolId) {
            $groups[$poolId] = $this->getBannerGroup($poolId, $names[$poolId]);
        }

        return $groups;
    }

    /**
     * The banner group of one pool: the kind of a known pool id, else the kind read from its banner name, else default
     * limits. Resolved at read time only (nothing about the kind is stored), so a change here fixes every stored pull.
     *
     * @return array{key: string, name: string, categories: list<string>, s_max_pity: int, s_soft_pity: ?int, a_max_pity: int, kind: ?string, rate_up: bool}
     */
    public function getBannerGroup(string $poolId, ?string $bannerName = null): array
    {
        $kind = $this->resolveBannerKind($poolId, $bannerName);
        $kindConfig = $kind !== null ? self::BANNER_KINDS[$kind] : null;
        $bannerName = $bannerName !== null && trim($bannerName) !== '' ? trim($bannerName) : null;

        // The "unknown" pool keeps its own label, so that it is never taken for the real pool of the same name
        $name = match (true) {
            isset(self::POOL_KINDS[$poolId]) => (string) $kindConfig['name'],
            $poolId === self::POOL_UNKNOWN => $bannerName !== null ? sprintf('Unknown banner (%s)', $bannerName) : 'Unknown banner',
            $bannerName !== null => $bannerName,
            $kindConfig !== null => (string) $kindConfig['name'],
            default => sprintf('Banner %s', $poolId),
        };

        return [
            'key' => $poolId,
            'name' => $name,
            'categories' => [$poolId],
            's_max_pity' => $kindConfig['s_max_pity'] ?? self::DEFAULT_S_MAX_PITY,
            's_soft_pity' => $kindConfig['s_soft_pity'] ?? null,
            'a_max_pity' => self::A_MAX_PITY,
            'kind' => $kind,
            'rate_up' => $kindConfig['rate_up'] ?? false,
        ];
    }

    /**
     * Name of each known pool id, as the game shows it. The PowerShell export script keeps the same list for its
     * messages (SilverPalaceExportScriptTemplateTest checks it).
     *
     * @return array<string, string>
     */
    public static function knownPoolNames(): array
    {
        return array_map(static fn (string $kind): string => self::BANNER_KINDS[$kind]['name'], self::POOL_KINDS);
    }

    /**
     * Kind of a banner: by pool id when it is known, else by the English keywords of its name ("Debut", "Repertoire",
     * "Monologue", "Limited"); null when none matches (a name in another export language, a banner title).
     */
    public function resolveBannerKind(string $poolId, ?string $bannerName = null): ?string
    {
        if (isset(self::POOL_KINDS[$poolId])) {
            return self::POOL_KINDS[$poolId];
        }

        $name = mb_strtolower((string) $bannerName);
        $limited = str_contains($name, 'limited');

        return match (true) {
            str_contains($name, 'debut') => self::KIND_DEBUT,
            str_contains($name, 'monologue') => $limited ? self::KIND_LIMITED_MONOLOGUE : self::KIND_STANDARD_MONOLOGUE,
            str_contains($name, 'repertoire') => $limited ? self::KIND_LIMITED_REPERTOIRE : self::KIND_STANDARD_REPERTOIRE,
            // The rate-up character banner is the main limited one
            $limited => self::KIND_LIMITED_REPERTOIRE,
            default => null,
        };
    }

    /**
     * Rarity (stars) of a game level: 0 = 3★, 1-2 = 4★, 3-4 = 5★; null for any other value.
     */
    public static function rarityForLevel(int $level): ?int
    {
        return match ($level) {
            0 => self::RARITY_3,
            1, 2 => self::RARITY_4,
            3, 4 => self::RARITY_5,
            default => null,
        };
    }

    /**
     * Rate-up flag of a game level: true for the rate-up levels (2 and 4), false for the other 4★ and 5★ levels,
     * null for a 3★.
     */
    public static function isUpForLevel(int $level): ?bool
    {
        return match ($level) {
            2, 4 => true,
            1, 3 => false,
            default => null,
        };
    }
}
