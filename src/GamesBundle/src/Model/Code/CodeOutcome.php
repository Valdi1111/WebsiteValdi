<?php

namespace App\GamesBundle\Model\Code;

/**
 * What the site knows about a redeem code of a profile, after the answer of the publisher.
 */
enum CodeOutcome: string
{
    case Redeemed = 'redeemed';

    case AlreadyUsed = 'already_used';

    /** Nothing to do about it: expired, unknown, over the limit, of another region */
    case Refused = 'refused';

    /** The player can do something about it, and the site does not send it again */
    case ByHand = 'by_hand';

    /** The player was told to redeem it by hand, and the site still tries */
    case NotYet = 'not_yet';

    /** Processed by an older version, which did not keep the answer */
    case Uncertain = 'uncertain';

    public function isLeftToPlayer(): bool
    {
        return $this === self::ByHand || $this === self::NotYet;
    }
}
