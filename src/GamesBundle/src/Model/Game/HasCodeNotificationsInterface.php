<?php

namespace App\GamesBundle\Model\Game;

/**
 * The game has redeem codes that the site does not redeem: new codes are notified, and the player redeems them in game.
 *
 * Capability of the "code_redeem" profile setting of the providers that only notify.
 */
interface HasCodeNotificationsInterface
{
    /**
     * Path of the active codes of the game on the redeem codes source (games.redeemable_codes.client).
     */
    public function getRedeemCodesPath(): string;

    /**
     * Where the player redeems a code, shown in the notification.
     */
    public function getRedeemCodeInstructions(): string;
}
