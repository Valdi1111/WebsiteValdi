<?php

namespace App\Tests\ElementagamesBundle\Service;

use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Exception\ElementagamesApiException;
use App\ElementagamesBundle\Exception\ElementagamesAuthException;
use App\ElementagamesBundle\Exception\ElementagamesUnavailableException;
use App\ElementagamesBundle\Model\Gift\GiftHistoryPage;
use App\ElementagamesBundle\Model\Gift\RedeemResult;
use App\ElementagamesBundle\Model\Sdk\ElementaSession;
use App\ElementagamesBundle\Service\ElementagamesRedeemService;
use App\ElementagamesBundle\Service\Sdk\ElementaGiftClient;
use App\ElementagamesBundle\Service\SilverPalaceService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;

#[AllowMockObjectsWithoutExpectations]
class ElementagamesRedeemServiceTest extends TestCase
{
    private ElementaGiftClient&MockObject $giftClient;
    private EntityManagerInterface&MockObject $entityManager;

    protected function setUp(): void
    {
        $this->giftClient = $this->createMock(ElementaGiftClient::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
    }

    private function createService(): ElementagamesRedeemService
    {
        return new ElementagamesRedeemService(
            $this->giftClient,
            $this->entityManager,
            new ServiceLocator([SilverPalaceService::GAME_ID => static fn (): SilverPalaceService => new SilverPalaceService(new NullLogger())]),
            new NullLogger(),
        );
    }

    private static function createProfile(int $gameId = SilverPalaceService::GAME_ID, ?string $serverId = '978'): ElementagamesGameProfile
    {
        $account = (new ElementagamesAccount())
            ->setAccountUid('880000000001')
            ->setChannelToken('channel-token')
            ->setHeiToken('hei-token')
            ->setUdid('udid-1');
        $profile = (new ElementagamesGameProfile())->setGameId($gameId)->setGameUid('4000000001')->setServerId($serverId);
        $account->addGameProfile($profile);

        return $profile;
    }

    public function testRedeemUsesTheAccountSessionAndTheRoleOfTheProfile(): void
    {
        $profile = self::createProfile();
        $this->giftClient->expects($this->once())->method('exchange')
            ->with(new ElementaSession('channel-token', 'hei-token', 'udid-1'), '880000000001', '4000000001', '978', 'SP777')
            ->willReturn(new RedeemResult(RedeemResult::REDEEMED, 'SP777', 'ok'));
        $this->entityManager->expects($this->never())->method('flush');

        $result = $this->createService()->redeem($profile, 'SP777');

        self::assertSame(RedeemResult::REDEEMED, $result->status);
    }

    public function testARefusedSessionFlagsTheAccountBeforeTheErrorGoesOn(): void
    {
        $profile = self::createProfile();
        $this->giftClient->method('history')->willThrowException(new ElementagamesAuthException(apiCode: -3));
        $this->entityManager->expects($this->once())->method('flush');

        try {
            $this->createService()->history($profile, 1);
            self::fail('Expected an ElementagamesAuthException.');
        } catch (ElementagamesAuthException) {
        }

        self::assertTrue($profile->getAccount()->isTokenRefreshFailed());
    }

    public function testARefusedCodeOrAnOutageLeavesTheAccountAlone(): void
    {
        $profile = self::createProfile();
        $this->giftClient->method('exchange')->willThrowException(new ElementagamesApiException('The code does not exist.', -7));
        $this->giftClient->method('history')->willThrowException(new ElementagamesUnavailableException());
        $this->entityManager->expects($this->never())->method('flush');
        $service = $this->createService();

        foreach ([static fn () => $service->redeem($profile, 'NOPE1234'), static fn () => $service->history($profile, 1)] as $call) {
            try {
                $call();
                self::fail('Expected an ElementagamesApiException.');
            } catch (ElementagamesApiException $e) {
                self::assertNotInstanceOf(ElementagamesAuthException::class, $e);
            }
        }

        self::assertFalse($profile->getAccount()->isTokenRefreshFailed());
    }

    public function testHistoryPassesThePage(): void
    {
        $profile = self::createProfile();
        $page = new GiftHistoryPage([], 0, 3, 10);
        $this->giftClient->expects($this->once())->method('history')
            ->with($this->anything(), '880000000001', '4000000001', '978', 3)
            ->willReturn($page);

        self::assertSame($page, $this->createService()->history($profile, 3));
    }

    public function testAGameWithoutCodesIsRefusedBeforeAnyCall(): void
    {
        $this->giftClient->expects($this->never())->method('exchange');

        $this->expectException(ElementagamesApiException::class);
        $this->expectExceptionMessage('no code redemption');

        $this->createService()->redeem(self::createProfile(gameId: 99), 'SP777');
    }

    public function testAProfileWithoutServerAsksForASync(): void
    {
        $this->giftClient->expects($this->never())->method('exchange');

        $this->expectException(ElementagamesApiException::class);
        $this->expectExceptionMessage('sync the profiles first');

        $this->createService()->redeem(self::createProfile(serverId: null), 'SP777');
    }

    public function testAnAccountWithoutSessionMustLogInAgain(): void
    {
        $profile = (new ElementagamesGameProfile())->setGameId(SilverPalaceService::GAME_ID)->setGameUid('4000000001')->setServerId('978');
        (new ElementagamesAccount())->setAccountUid('880000000001')->addGameProfile($profile);
        $this->giftClient->expects($this->never())->method('history');

        $this->expectException(ElementagamesAuthException::class);

        $this->createService()->history($profile, 1);
    }
}
