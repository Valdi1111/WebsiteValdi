<?php

namespace App\Tests\ElementagamesBundle\Controller;

use App\ElementagamesBundle\Controller\ApiGameProfileCodesController;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Model\Gift\GiftHistoryPage;
use App\ElementagamesBundle\Model\Gift\GiftRedemption;
use App\ElementagamesBundle\Model\Gift\RedeemCodeRequest;
use App\ElementagamesBundle\Model\Gift\RedeemResult;
use App\ElementagamesBundle\Service\ElementagamesRedeemService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Serializer;

/**
 * Actions called directly (MapEntity needs the database); access control is covered by GameAccountOwnerRoutesTest.
 */
class ApiGameProfileCodesControllerTest extends TestCase
{
    private static function withId(object $entity, int $id): object
    {
        (new \ReflectionProperty($entity::class, 'id'))->setValue($entity, $id);

        return $entity;
    }

    /**
     * @return array{ElementagamesAccount, ElementagamesGameProfile}
     */
    private static function accountWithProfile(): array
    {
        $account = self::withId(new ElementagamesAccount(), 7);
        $profile = self::withId(new ElementagamesGameProfile(), 3);
        $account->addGameProfile($profile);

        return [$account, $profile];
    }

    private static function controller(ElementagamesRedeemService $service): ApiGameProfileCodesController
    {
        $controller = new ApiGameProfileCodesController($service);
        $container = new Container();
        $container->set('serializer', new Serializer([], [new JsonEncoder()]));
        $controller->setContainer($container);

        return $controller;
    }

    public function testRedeemAnswersTheStatusOfTheCode(): void
    {
        [$account, $profile] = self::accountWithProfile();
        $service = $this->createMock(ElementagamesRedeemService::class);
        $service->expects($this->once())->method('redeem')->with($profile, 'SP777')
            ->willReturn(new RedeemResult(RedeemResult::ALREADY_REDEEMED, 'SP777', 'Already owned.'));

        $response = self::controller($service)->redeem($account, $profile, (new RedeemCodeRequest())->setCode(' sp777 '));

        self::assertSame(['status' => 'already_redeemed', 'code' => 'SP777', 'message' => 'Already owned.'], json_decode($response->getContent(), true));
    }

    public function testHistorySendsTheTimesWithTheirOffset(): void
    {
        [$account, $profile] = self::accountWithProfile();
        $service = $this->createMock(ElementagamesRedeemService::class);
        $service->expects($this->once())->method('history')->with($profile, 2)
            ->willReturn(new GiftHistoryPage([
                GiftRedemption::fromAnswer(['id' => 362674, 'code' => 'SILVERGIFT', 'created_at' => '2026-12-15 01:21:13']),
                new GiftRedemption('362600', 'SPNOTIME', null),
            ], 11, 2, 10));

        $response = self::controller($service)->history($account, $profile, 2);

        self::assertSame([
            'items' => [
                ['id' => '362674', 'code' => 'SILVERGIFT', 'redeemed_at' => '2026-12-15T01:21:13+08:00'],
                ['id' => '362600', 'code' => 'SPNOTIME', 'redeemed_at' => null],
            ],
            'total' => 11,
            'page' => 2,
            'limit' => 10,
        ], json_decode($response->getContent(), true));
    }

    public function testAProfileOfAnotherAccountIsNotFound(): void
    {
        [$account] = self::accountWithProfile();
        [, $otherProfile] = self::accountWithProfile();
        $otherAccount = $otherProfile->getAccount();
        self::withId($otherAccount, 8);
        $service = $this->createMock(ElementagamesRedeemService::class);
        $service->expects($this->never())->method('redeem');

        $this->expectException(NotFoundHttpException::class);

        self::controller($service)->redeem($account, $otherProfile, (new RedeemCodeRequest())->setCode('SP777'));
    }
}
