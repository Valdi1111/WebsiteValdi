<?php

namespace App\GamesBundle\Model\Game;

/**
 * The game has redeem codes that the player redeems in game: new codes are notified.
 *
 * Capability of the "code_redeem" profile setting of the providers that only notify. Gryphline extends it: the site
 * redeems the codes, and notifies the ones that it cannot redeem.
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
