<?php

namespace App\ElementagamesBundle\Service;

use App\ElementagamesBundle\Model\Game\GameInterface;
use App\ElementagamesBundle\Model\Game\HasCodeRedeemInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Target;

#[AutoconfigureTag(name: 'elementagames.game.biz', attributes: ['key' => self::GAME_BIZ])]
#[AutoconfigureTag(name: 'elementagames.game.id', attributes: ['key' => self::GAME_ID])]
class SilverPalaceService implements GameInterface, HasCodeRedeemInterface
{
    public const int GAME_ID = 1;
    public const string GAME_BIZ = 'sp';
    public const string GAME_NAME = 'Silver Palace';
    public const string PASSPORT_APP_ID = 'silver';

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
     * Display timezone of each region: fixed offsets without DST, as for the other gacha servers. Not verified for
     * Silver Palace yet (the times of the game and of the code redemption history carry no offset).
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
        return null;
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
}
