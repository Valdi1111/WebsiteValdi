<?php

namespace App\Tests\ElementagamesBundle\Service;

use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Exception\ElementagamesApiException;
use App\ElementagamesBundle\Model\Gift\RedeemResult;
use App\ElementagamesBundle\Service\ElementagamesCodeRedeemer;
use App\ElementagamesBundle\Service\ElementagamesRedeemService;
use App\ElementagamesBundle\Service\SilverPalaceService;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;

class ElementagamesCodeRedeemerTest extends TestCase
{
    private function createRedeemer(RedeemResult|ElementagamesApiException|null $answer = null): ElementagamesCodeRedeemer
    {
        $service = $this->createStub(ElementagamesRedeemService::class);
        if ($answer instanceof RedeemResult) {
            $service->method('redeem')->willReturn($answer);
        } elseif ($answer !== null) {
            $service->method('redeem')->willThrowException($answer);
        }

        return new ElementagamesCodeRedeemer($service, new ServiceLocator([
            SilverPalaceService::GAME_ID => static fn (): SilverPalaceService => new SilverPalaceService(new NullLogger()),
        ]));
    }

    private static function profile(int $gameId = SilverPalaceService::GAME_ID): ElementagamesGameProfile
    {
        return new ElementagamesGameProfile()->setGameId($gameId);
    }

    public function testOnlySilverPalaceIsSupported(): void
    {
        $redeemer = $this->createRedeemer();

        $this->assertTrue($redeemer->supports(self::profile()));
        $this->assertFalse($redeemer->supports(self::profile(999)));
        $this->assertFalse($redeemer->supports(new HoyoverseGameProfile()->setGameId(SilverPalaceService::GAME_ID)));
    }

    public function testTheAnswerOfElementaBecomesTheResult(): void
    {
        $redeemed = $this->createRedeemer(new RedeemResult(RedeemResult::REDEEMED, 'SP777', 'Code redeemed.'))->redeem(self::profile(), 'SP777');
        $this->assertTrue($redeemed->redeemed);
        $this->assertSame('Code redeemed.', $redeemed->message);

        $already = $this->createRedeemer(new RedeemResult(RedeemResult::ALREADY_REDEEMED, 'SP777', 'You already own this item.'))->redeem(self::profile(), 'SP777');
        $this->assertFalse($already->redeemed);
        $this->assertSame('You already own this item.', $already->message);

        $refused = $this->createRedeemer(new ElementagamesApiException('Invalid code.', -13))->redeem(self::profile(), 'SP777');
        $this->assertFalse($refused->redeemed);
        $this->assertSame('Invalid code.', $refused->message);
    }
}
