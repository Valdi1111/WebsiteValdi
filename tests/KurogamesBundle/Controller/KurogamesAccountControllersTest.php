<?php

namespace App\Tests\KurogamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Auth\LoginStepResult;
use App\GamesBundle\Model\Auth\SubmitCaptchaRequest;
use App\GamesBundle\Service\GeetestService;
use App\KurogamesBundle\Controller\ApiAccountAuthController;
use App\KurogamesBundle\Controller\ApiAccountsController;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Exception\KurogamesAuthException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Model\Auth\KurogamesLoginStepResult;
use App\KurogamesBundle\Model\Auth\StartLoginRequest;
use App\KurogamesBundle\Repository\KurogamesAccountRepository;
use App\KurogamesBundle\Service\KurogamesAuthService;
use App\KurogamesBundle\Service\KurogamesProfileSyncService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Ownership of the {account} routes is enforced by #[IsGranted(GAME_ACCOUNT_OWNER)] (see GameAccountOwnerRoutesTest).
 */
class KurogamesAccountControllersTest extends TestCase
{
    /** @var list<array{mixed, array<string, mixed>}> Data and context of each serialized response */
    private array $serialized = [];

    protected function setUp(): void
    {
        $this->serialized = [];
    }

    private static function createUser(int $id = 1): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private function attachContainer(object $controller): void
    {
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturnCallback(function (mixed $data, string $format, array $context = []): string {
            $this->serialized[] = [$data, $context];

            return '{}';
        });

        $container = new Container();
        $container->set('serializer', $serializer);
        $controller->setContainer($container);
    }

    public function testLoginStartReturns201ForANewAccountAnd200Otherwise(): void
    {
        $user = self::createUser();
        $account = (new KurogamesAccount())->setUser($user);
        $results = [
            new KurogamesLoginStepResult(LoginStepResult::STATUS_AUTHENTICATED, account: $account, created: true),
            new KurogamesLoginStepResult(LoginStepResult::STATUS_AUTHENTICATED, account: $account),
            new KurogamesLoginStepResult(LoginStepResult::STATUS_CAPTCHA_REQUIRED, loginSessionId: 'sess-1', captcha: ['version' => 4]),
        ];

        $authService = $this->createMock(KurogamesAuthService::class);
        $authService->expects($this->exactly(3))->method('startLogin')
            ->willReturnCallback(function (User $u, string $email, string $password, ?KurogamesAccount $relogin = null) use ($user, &$results): KurogamesLoginStepResult {
                $this->assertSame($user, $u);
                $this->assertSame(['rover@example.com', 'pwd123'], [$email, $password]);
                $this->assertNull($relogin);

                return array_shift($results);
            });

        $controller = new ApiAccountAuthController($authService, $this->createStub(GeetestService::class));
        $this->attachContainer($controller);
        $payload = new StartLoginRequest('rover@example.com', 'pwd123');

        $this->assertSame(Response::HTTP_CREATED, $controller->loginStart($user, $payload)->getStatusCode());
        $this->assertSame(Response::HTTP_OK, $controller->loginStart($user, $payload)->getStatusCode());
        $this->assertSame(Response::HTTP_OK, $controller->loginStart($user, $payload)->getStatusCode());
        $this->assertSame(['gameProfiles'], $this->serialized[0][1][AbstractNormalizer::IGNORED_ATTRIBUTES]);
    }

    public function testReloginStartTargetsTheAccount(): void
    {
        $user = self::createUser();
        $account = (new KurogamesAccount())->setUser($user);

        $authService = $this->createMock(KurogamesAuthService::class);
        $authService->expects($this->once())->method('startLogin')
            ->with($user, 'rover@example.com', 'pwd123', $account)
            ->willReturn(new KurogamesLoginStepResult(LoginStepResult::STATUS_AUTHENTICATED, account: $account));

        $controller = new ApiAccountAuthController($authService, $this->createStub(GeetestService::class));
        $this->attachContainer($controller);

        $response = $controller->reloginStart($user, $account, new StartLoginRequest('rover@example.com', 'pwd123'));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testLoginCaptchaAndGeetestFrame(): void
    {
        $user = self::createUser();
        $authService = $this->createMock(KurogamesAuthService::class);
        $geetestService = $this->createMock(GeetestService::class);

        $authService->expects($this->once())->method('submitCaptcha')
            ->with($user, 'sess-kuro-1', ['lot_number' => '99'])
            ->willReturn(new KurogamesLoginStepResult(LoginStepResult::STATUS_AUTHENTICATED, created: true));
        $authService->expects($this->once())->method('getSessionCaptchaConfig')
            ->with($user, 'sess-kuro-1')
            ->willReturn(['version' => 4, 'captcha_id' => 'gt4-id']);
        $geetestService->expects($this->once())->method('createFrameResponse')
            ->with(['version' => 4, 'captcha_id' => 'gt4-id'], 4)
            ->willReturn(new Response('<html>kuro-captcha</html>', Response::HTTP_OK, ['Referrer-Policy' => 'no-referrer']));

        $controller = new ApiAccountAuthController($authService, $geetestService);
        $this->attachContainer($controller);

        $captchaRequest = (new SubmitCaptchaRequest())->setLoginSessionId('sess-kuro-1')->setCaptcha(['lot_number' => '99']);
        $this->assertSame(Response::HTTP_CREATED, $controller->loginCaptcha($user, $captchaRequest)->getStatusCode());

        $frame = $controller->geetestFrame(Request::create('/api/kurogames/accounts/login/geetest-frame', 'GET', ['login_session_id' => ' sess-kuro-1 ']), $user);
        $this->assertSame(Response::HTTP_OK, $frame->getStatusCode());
        $this->assertSame('no-referrer', $frame->headers->get('Referrer-Policy'));

        $this->expectException(BadRequestHttpException::class);
        $controller->geetestFrame(Request::create('/api/kurogames/accounts/login/geetest-frame'), $user);
    }

    public function testAccountsGetListsTheAccountsOfTheUser(): void
    {
        $user = self::createUser();
        $account = (new KurogamesAccount())->setUser($user);
        $repository = $this->createMock(KurogamesAccountRepository::class);
        $repository->expects($this->once())->method('findBy')->with(['user' => $user], ['id' => 'ASC'])->willReturn([$account]);

        $controller = new ApiAccountsController($this->createStub(EntityManagerInterface::class), $repository);
        $this->attachContainer($controller);

        $this->assertSame(Response::HTTP_OK, $controller->apiAccountsGet($user)->getStatusCode());
        $this->assertSame([$account], $this->serialized[0][0]);
    }

    public function testAccountsSyncReturnsTheProfiles(): void
    {
        $account = new KurogamesAccount();
        $profile = (new KurogamesGameProfile())->setGameUid('600123456');
        $sync = $this->createMock(KurogamesProfileSyncService::class);
        $sync->expects($this->once())->method('syncProfiles')->with($account)->willReturn([$profile]);

        $controller = new ApiAccountsController($this->createStub(EntityManagerInterface::class), $this->createStub(KurogamesAccountRepository::class));
        $this->attachContainer($controller);

        $this->assertSame(Response::HTTP_OK, $controller->apiAccountsSync($account, $sync)->getStatusCode());
        $this->assertSame([$profile], $this->serialized[0][0]);
    }

    public function testAccountsSyncLetsTheKuroErrorsCarryTheirStatus(): void
    {
        $controller = new ApiAccountsController($this->createStub(EntityManagerInterface::class), $this->createStub(KurogamesAccountRepository::class));
        $this->attachContainer($controller);

        // Rendered by UserFacingHttpExceptionSubscriber with the status of the exception
        foreach ([[new KurogamesAuthException(), Response::HTTP_CONFLICT], [new KurogamesUnavailableException(), Response::HTTP_BAD_GATEWAY]] as [$error, $status]) {
            $sync = $this->createStub(KurogamesProfileSyncService::class);
            $sync->method('syncProfiles')->willThrowException($error);

            try {
                $controller->apiAccountsSync(new KurogamesAccount(), $sync);
                $this->fail('The Kuro error must reach the exception subscriber');
            } catch (KurogamesAuthException|KurogamesUnavailableException $e) {
                $this->assertSame($status, $e->getStatusCode());
            }
        }
    }

    public function testAccountsDeleteRemovesTheAccount(): void
    {
        $account = new KurogamesAccount();
        (new \ReflectionProperty(KurogamesAccount::class, 'id'))->setValue($account, 9);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())->method('remove')->with($account);
        $entityManager->expects($this->once())->method('flush');

        $controller = new ApiAccountsController($entityManager, $this->createStub(KurogamesAccountRepository::class));
        $this->attachContainer($controller);

        $this->assertSame(Response::HTTP_OK, $controller->apiAccountsDelete($account)->getStatusCode());
        $this->assertSame(['id' => 9], $this->serialized[0][0]);
    }
}
