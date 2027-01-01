<?php

namespace App\GryphlineBundle\Model\Game;

use App\GamesBundle\Model\Game\HasCodeNotificationsInterface;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Exception\SkportUnavailableException;
use App\GryphlineBundle\Model\Code\GiftCodeAnswer;

/**
 * The site redeems the codes of the game and notifies the result. The instructions of the parent interface are for the
 * codes left to the player.
 */
interface HasCodeRedemptionInterface extends HasCodeNotificationsInterface
{
    /**
     * @param string $u8Token token of the player (SkportAuthService::getEndfieldU8Token())
     *
     * @throws SkportUnavailableException when there is no answer
     */
    public function redeemCode(GryphlineGameProfile $profile, string $u8Token, string $code): GiftCodeAnswer;
}
