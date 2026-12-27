<?php

namespace App\KurogamesBundle\Service;

use App\GamesBundle\Model\Game\HasDailiesInterface;
use App\GamesBundle\Model\Game\HasNotesInterface;
use App\GamesBundle\Model\Game\HasStaminaInterface;
use App\GamesBundle\Model\Game\HasWeekliesInterface;
use App\GamesBundle\Model\Game\RuntimeAccountDataInterface;
use App\GamesBundle\Model\GameNotes\GameNotesDailies;
use App\GamesBundle\Model\GameNotes\GameNotesMetricCheckType;
use App\GamesBundle\Model\GameNotes\GameNotesProgressMetric;
use App\GamesBundle\Model\GameNotes\GameNotesStamina;
use App\GamesBundle\Model\GameNotes\GameNotesWeeklies;
use App\KurogamesBundle\KurogamesBundle;
use App\KurogamesBundle\Model\Game\GameInterface;
use App\KurogamesBundle\Model\Game\HasCodeNotificationsInterface;
use App\KurogamesBundle\Model\Game\NotesTrait;
use App\KurogamesBundle\Model\Notes\WutheringWavesNotes;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * @implements HasNotesInterface<WutheringWavesNotes>
 */
#[AutoconfigureTag(name: 'kurogames.game.biz', attributes: ['key' => self::GAME_BIZ])]
#[AutoconfigureTag(name: 'kurogames.game.id', attributes: ['key' => self::GAME_ID])]
class WutheringWavesService implements GameInterface, HasNotesInterface, HasStaminaInterface, HasDailiesInterface, HasWeekliesInterface, HasCodeNotificationsInterface
{
    use NotesTrait;

    /** Id of the game in the Kuro launcher */
    public const int GAME_ID = 3;
    public const string GAME_BIZ = 'wuwa';
    public const string GAME_NAME = 'Wuthering Waves';
    /**
     * Icon of the game: the favicon of the official site, linked like Endfield's and Silver Palace's (never copied into
     * the project). The address without the version folder the page links (static4.0/favicon.ico, same file), so that
     * it outlives the next site update. A 36x36 icon file: browsers show it, at a small size. The profile sync stores
     * it as the profiles' icon.
     */
    public const string GAME_ICON = 'https://wutheringwaves.kurogames.com/favicon.ico';

    /** Waveplates cap */
    public const int MAX_STAMINA = 240;
    /** One Waveplate every 6 minutes */
    public const int STAMINA_REGEN_SECONDS = 360;
    public const int DAILY_ACTIVITY_MAX = 100;
    /**
     * Weekly boss challenges with rewards. UNVERIFIED: "WeeklyInstCount" was 3 with none done, never observed
     * above. Only the "done/max" text depends on it: the reminder relies on the challenges left alone.
     */
    public const int WEEKLY_CHALLENGES_MAX = 3;

    public const string REDEEM_CODES_PATH = '/codes/wuwa';

    public const string REGION_AMERICA = 'America';
    public const string REGION_EUROPE = 'Europe';
    public const string REGION_ASIA = 'Asia';
    public const string REGION_HMT = 'HMT';
    public const string REGION_SEA = 'SEA';

    /**
     * Region (key of the launcher role list) => server id. Only Europe is verified against a live account.
     */
    public const array SERVER_IDS = [
        self::REGION_AMERICA => '591d6af3a3090d8ea00d8f86cf6d7501',
        self::REGION_EUROPE => '6eb2a235b30d05efd77bedb5cf60999e',
        self::REGION_ASIA => '86d52186155b148b5c138ceb41be9650',
        self::REGION_HMT => '919752ae5ea09c1ced910dd668a63ffb',
        self::REGION_SEA => '10cd7254d57e58ae560b15d51e34b4c8',
    ];

    /**
     * First digit of the game UID => region.
     */
    private const array UID_REGIONS = [
        '5' => self::REGION_AMERICA,
        '6' => self::REGION_EUROPE,
        '7' => self::REGION_ASIA,
        '8' => self::REGION_HMT,
        '9' => self::REGION_SEA,
    ];

    /**
     * @param array<string, string> $timezones Region => timezone (kurogames.timezones); the bundle defaults fill the gaps
     */
    public function __construct(
        #[Target('kurogames.ww')]
        private readonly LoggerInterface $logger,
        #[Autowire(param: 'kurogames.timezones')]
        private readonly array $timezones = [],
    ) {
    }

    public static function getGameId(): int
    {
        return self::GAME_ID;
    }

    public static function getGameBiz(): string
    {
        return self::GAME_BIZ;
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

    public function getRegions(): array
    {
        return array_keys(self::SERVER_IDS);
    }

    public function getServerId(?string $region): ?string
    {
        return self::SERVER_IDS[(string) $region] ?? null;
    }

    public function getRegionForServerId(?string $serverId): ?string
    {
        $region = array_search(strtolower((string) $serverId), self::SERVER_IDS, true);

        return false === $region ? null : $region;
    }

    public function getRegionForUid(?string $gameUid): ?string
    {
        $gameUid = trim((string) $gameUid);

        return '' === $gameUid ? null : (self::UID_REGIONS[$gameUid[0]] ?? null);
    }

    public function getServerTimezone(string $region): \DateTimeZone
    {
        $timezone = $this->timezones[$region] ?? KurogamesBundle::DEFAULT_TIMEZONES[$region] ?? null;
        if (null === $timezone) {
            throw new \InvalidArgumentException(sprintf('Unknown Wuthering Waves region "%s".', $region));
        }

        return new \DateTimeZone($timezone);
    }

    public function getRegenRate(): int
    {
        return self::STAMINA_REGEN_SECONDS;
    }

    public function getMaxStamina(): int
    {
        return self::MAX_STAMINA;
    }

    /**
     * Waveplates. The full time is an instant given by Kuro ("EnergyRecoverTime"), 0 once they are full.
     * Waveplate Crystals ("StoreEnergy") are on the notes, but the shared stamina view has no place for them.
     */
    public function getStaminaData(RuntimeAccountDataInterface $account): GameNotesStamina
    {
        /** @var WutheringWavesNotes $notes */
        $notes = $this->getNotes($account);

        $stamina = new GameNotesStamina()
            ->setCurrentStamina($notes->energy)
            ->setMaxStamina($notes->maxEnergy ?? self::MAX_STAMINA);

        $fullAt = $notes->getEnergyFullAt();
        if (null !== $fullAt) {
            $fetchedAt = $notes->getFetchedAt();

            return $stamina
                ->setFullAt($fullAt)
                ->setStaminaRecoverTime(null !== $fetchedAt ? max(0, $fullAt->getTimestamp() - $fetchedAt->getTimestamp()) : null);
        }

        return $stamina->isFull() ? $stamina->setStaminaRecoverTime(0) : $stamina;
    }

    /**
     * Daily activity points ("Liveness"). No metric when Kuro does not send them: an unknown value is never
     * reminded.
     */
    public function getDailiesData(RuntimeAccountDataInterface $account): GameNotesDailies
    {
        /** @var WutheringWavesNotes $notes */
        $notes = $this->getNotes($account);

        $dailies = new GameNotesDailies();
        if (null === $notes->liveness) {
            return $dailies;
        }

        return $dailies->addDaily(
            new GameNotesProgressMetric()
                ->setName('Daily Activity')
                ->setCurrentValue($notes->liveness)
                ->setMaxValue($notes->livenessMax ?? self::DAILY_ACTIVITY_MAX)
                ->setUnlocked($notes->livenessUnlocked ?? true)
        );
    }

    /**
     * Weekly boss challenges. Kuro sends the challenges LEFT ("WeeklyInstCount"), not the ones done: the metric
     * is done when none is left, and shows "done/max" (max minus left, never below 0). The weekly activity points
     * are not exposed by the launcher API.
     */
    public function getWeekliesData(RuntimeAccountDataInterface $account): GameNotesWeeklies
    {
        /** @var WutheringWavesNotes $notes */
        $notes = $this->getNotes($account);

        $weeklies = new GameNotesWeeklies();
        if (null === $notes->weeklyChallengesLeft) {
            return $weeklies;
        }

        $weeklies->setResetsAt($notes->weeklyResetAfterFetch($this->getServerTimezone((string) $account->getGameProfile()->getRegion())));

        return $weeklies->addWeekly(
            new GameNotesProgressMetric()
                ->setName('Weekly Challenges')
                ->setCheckType(GameNotesMetricCheckType::CURRENT_EQUALS_ZERO)
                ->setCurrentValue(max(0, $notes->weeklyChallengesLeft))
                ->setMaxValue(self::WEEKLY_CHALLENGES_MAX)
        );
    }

    public function getRedeemCodesPath(): string
    {
        return self::REDEEM_CODES_PATH;
    }

    public function getRedeemCodeInstructions(): string
    {
        return 'Redeem in game: Settings → Other Settings → Redemption Code (from Union Level 2).';
    }
}
