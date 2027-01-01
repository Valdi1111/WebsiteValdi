<?php

namespace App\GryphlineBundle\Model\Game;

use App\GamesBundle\Model\Game\HasCodeRedemptionInterface as BaseHasCodeRedemptionInterface;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Exception\SkportUnavailableException;
use App\GryphlineBundle\Model\Code\GiftCodeAnswer;

/**
 * The site redeems the codes of the game and notifies the result.
 */
interface HasCodeRedemptionInterface extends BaseHasCodeRedemptionInterface
{
    /**
     * @param string $u8Token token of the player (SkportAuthService::getEndfieldU8Token())
     *
     * @throws SkportUnavailableException when there is no answer
     */
    public function redeemCode(GryphlineGameProfile $profile, string $u8Token, string $code): GiftCodeAnswer;
}
