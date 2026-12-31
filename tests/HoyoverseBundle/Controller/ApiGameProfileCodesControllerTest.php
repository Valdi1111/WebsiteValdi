<?php

namespace App\Tests\HoyoverseBundle\Controller;

use App\GamesBundle\Model\Code\CodeRedeemResult;
use App\GamesBundle\Model\Code\RedeemCodeRequest;
use App\HoyoverseBundle\Controller\ApiGameProfileCodesController;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Service\Code\HoyoverseCodeRedeemer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Serializer;

/**
 * The action called directly (MapEntity needs the database); access control is covered by GameAccountOwnerRoutesTest.
 */
class ApiGameProfileCodesControllerTest extends TestCase
{
    private static function profile(int $accountId = 7): HoyoverseGameProfile
    {
        $account = new HoyoverseAccount();
        new \ReflectionProperty(HoyoverseAccount::class, 'id')->setValue($account, $accountId);

        return new HoyoverseGameProfile()->setAccount($account);
    }

    /**
     * @return array<string, mixed>
     */
    private static function redeem(HoyoverseCodeRedeemer $redeemer, HoyoverseGameProfile $profile, ?HoyoverseAccount $account = null, ?Request $request = null): array
    {
        $controller = new ApiGameProfileCodesController($redeemer);
        $container = new Container();
        $container->set('serializer', new Serializer([], [new JsonEncoder()]));
        $controller->setContainer($container);
        $response = $controller->redeem($request ?? new Request(), $account ?? $profile->getAccount(), $profile, new RedeemCodeRequest()->setCode(' genshingift '));

        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testARedeemedCode(): void
    {
        $profile = self::profile();
        $redeemer = $this->createMock(HoyoverseCodeRedeemer::class);
        $redeemer->method('supports')->willReturn(true);
        $redeemer->expects($this->once())->method('redeem')->with($profile, 'GENSHINGIFT')->willReturn(CodeRedeemResult::redeemed('In the mail.'));

        // The page says itself where the rewards are
        $this->assertSame(['status' => 'redeemed', 'code' => 'GENSHINGIFT', 'message' => null], self::redeem($redeemer, $profile));
    }

    public function testARefusedCodeSaysWhy(): void
    {
        $redeemer = $this->createStub(HoyoverseCodeRedeemer::class);
        $redeemer->method('supports')->willReturn(true);
        $redeemer->method('redeem')->willReturn(CodeRedeemResult::refused('This code has expired.'));

        $this->assertSame(['status' => 'refused', 'code' => 'GENSHINGIFT', 'message' => 'This code has expired.'], self::redeem($redeemer, self::profile()));
    }

    public function testTheSessionIsSavedBeforeTheWait(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $request = new Request();
        $request->setSession($session);
        $redeemer = $this->createStub(HoyoverseCodeRedeemer::class);
        $redeemer->method('supports')->willReturn(true);
        $started = null;
        $redeemer->method('redeem')->willReturnCallback(static function () use ($session, &$started): CodeRedeemResult {
            $started = $session->isStarted();

            return CodeRedeemResult::redeemed('');
        });

        self::redeem($redeemer, self::profile(), request: $request);

        $this->assertFalse($started, 'The other requests of the user wait for an open session.');
    }

    public function testAGameWithoutWebRedemptionIsRefused(): void
    {
        $redeemer = $this->createMock(HoyoverseCodeRedeemer::class);
        $redeemer->method('supports')->willReturn(false);
        $redeemer->expects($this->never())->method('redeem');

        $this->expectException(BadRequestHttpException::class);

        self::redeem($redeemer, self::profile());
    }

    public function testAProfileOfAnotherAccountIsNotFound(): void
    {
        $redeemer = $this->createMock(HoyoverseCodeRedeemer::class);
        $redeemer->expects($this->never())->method('redeem');

        $this->expectException(NotFoundHttpException::class);

        self::redeem($redeemer, self::profile(), self::profile(8)->getAccount());
    }
}
