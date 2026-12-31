<?php

namespace App\GamesBundle\Model\Code;

use App\GamesBundle\Model\Game\GameProfileInterface;

/**
 * Redeems a code typed by the user on the profiles of one provider (tag games.code_redeemer, see GamesBundle), for the
 * callers that only know a GameProfileInterface: the chat command /redeem.
 */
interface CodeRedeemerInterface
{
    public const string TAG = 'games.code_redeemer';

    /**
     * Whether the profile is one of the provider's and the codes of its game can be redeemed from here. No API call:
     * fit for an autocomplete.
     */
    public function supports(GameProfileInterface $profile): bool;

    /**
     * Redeems the code now, on a supported profile. A refused code is a result, not an exception.
     *
     * @param string $code in capitals, without spaces
     */
    public function redeem(GameProfileInterface $profile, string $code): CodeRedeemResult;
}
