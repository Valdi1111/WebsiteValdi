<?php

namespace App\KurogamesBundle\Model\Game;

use Psr\Log\LoggerInterface;

/**
 * Base contract of a Kuro Games game service (located by the kurogames.game.id / kurogames.game.biz tags).
 */
interface GameInterface
{
    public static function getGameBiz(): string;

    public static function getGameId(): int;

    public function getGameName(): string;

    public function getIcon(): ?string;

    public function getLogger(): LoggerInterface;

    /**
     * Server regions of the game, as keyed by the launcher role list.
     *
     * @return list<string>
     */
    public function getRegions(): array;

    /**
     * Server id ("svr_id" / "serverId") of a region, or null when the region is unknown.
     */
    public function getServerId(?string $region): ?string;

    /**
     * Region of a server id, or null when unknown.
     */
    public function getRegionForServerId(?string $serverId): ?string;

    /**
     * Region told by the first digit of a game UID (fallback when the region is not known), or null.
     */
    public function getRegionForUid(?string $gameUid): ?string;

    /**
     * Fixed-offset timezone of the server of a region: convene record times and daily resets are in server time.
     *
     * @throws \InvalidArgumentException when the region is unknown
     */
    public function getServerTimezone(string $region): \DateTimeZone;
}
