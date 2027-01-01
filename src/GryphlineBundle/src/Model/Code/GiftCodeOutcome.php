<?php

namespace App\GryphlineBundle\Model\Code;

/**
 * What to do with a redeem code after the answer of Gryphline.
 */
enum GiftCodeOutcome
{
    case Redeemed;

    /** Nothing to do about it: unknown, expired, already used or over the limit */
    case Useless;

    /** The player can do something about it in the game */
    case ByHand;

    /** Gryphline may accept it at another time */
    case Later;

    /**
     * Codes of https://game-hub.gryphline.com/giftcode/api/redeem, with the meaning that the redemption page of the game
     * gives them (ef-webview.gryphline.com/page/giftcode). Seen in the answers: 11003, 11004, 11005 and 12001.
     */
    public static function fromApiCode(int $code): self
    {
        return match ($code) {
            0 => self::Redeemed,
            11000, 11003, 11007, // Invalid code
            11004, // Expired
            11005, 11010, // Already used by this player
            13001, 13002, 13003 => self::Useless, // Claim limit, or pack obtained through another channel
            11006, // Not started yet
            12002, 13005, // Service busy
            15001 => self::Later, // Too many attempts
            // 11002 asks for a confirmation, 11008, 11009 and 11011 for another channel or platform than the ones that the site
            // declares, 12001 for a named character (also the answer to a false token), 12003 and 12004 for other
            // requirements, 13004 for the support. An unknown code is for the player too: trying it again at every run would
            // never end
            default => self::ByHand,
        };
    }
}
