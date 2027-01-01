<?php

namespace App\Tests\GamesBundle\Fixtures;

use App\GamesBundle\Model\Game\HasCodeNotificationsInterface;

/**
 * Game service whose codes the player redeems in the game. One whose codes the site redeems:
 * new class extends FakeCodeGame implements HasCodeRedemptionInterface {}.
 */
class FakeCodeGame implements HasCodeNotificationsInterface
{
    public const string INSTRUCTIONS = 'Redeem it in game.';

    public function getRedeemCodesPath(): string
    {
        return '/codes/fake';
    }

    public function getRedeemCodeInstructions(): string
    {
        return self::INSTRUCTIONS;
    }
}
