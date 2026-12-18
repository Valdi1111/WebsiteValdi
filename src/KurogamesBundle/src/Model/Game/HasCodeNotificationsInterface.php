<?php

namespace App\KurogamesBundle\Model\Game;

/**
 * The game has redeem codes that can only be redeemed in game: new codes are notified, never redeemed for the user.
 *
 * Capability of the "code_redeem" profile setting (see KurogamesProfileSettings).
 */
interface HasCodeNotificationsInterface
{
    /**
     * Path of the active codes of the game on the redeem codes source (kurogames.redeemable_codes.client).
     */
    public function getRedeemCodesPath(): string;

    /**
     * Where the player redeems a code, shown in the notification.
     */
    public function getRedeemCodeInstructions(): string;
}
