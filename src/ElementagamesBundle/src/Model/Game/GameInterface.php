<?php

namespace App\ElementagamesBundle\Model\Game;

use Psr\Log\LoggerInterface;

/**
 * Base contract of an Elementa Games game service (located by the elementagames.game.id / .game.biz tags).
 */
interface GameInterface
{
    public static function getGameBiz(): string;

    public static function getGameId(): int;

    /**
     * Application id of the game in the Elementa passport ("silver" for Silver Palace): the role list mixes the roles
     * of every Elementa game of the account.
     */
    public static function getPassportAppId(): string;

    public function getGameName(): string;

    public function getIcon(): ?string;

    public function getLogger(): LoggerInterface;

    /**
     * Region code (e.g. "EU") of a server, from its id or, for an unknown id, its English name; null when unknown.
     */
    public function getRegionForServer(?string $serverId, ?string $serverName = null): ?string;

    /**
     * Timezone used to display server times for a region code.
     */
    public function getTimezoneForRegion(?string $region): string;
}
