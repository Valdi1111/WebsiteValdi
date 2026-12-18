<?php

namespace App\Tests\ElementagamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\ElementagamesBundle\Controller\ApiAccountAuthController;
use App\ElementagamesBundle\Controller\ApiAccountsController;
use App\ElementagamesBundle\Controller\ApiGameProfilesController;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Exception\ElementagamesAuthException;
use App\ElementagamesBundle\Model\Auth\StartLoginRequest;
use App\ElementagamesBundle\Repository\ElementagamesAccountRepository;
use App\ElementagamesBundle\Service\ElementagamesAuthService;
use App\ElementagamesBundle\Service\ElementagamesProfileSyncService;
use App\GamesBundle\Model\Auth\LoginStepResult;
use App\GamesBundle\Model\Auth\SubmitCaptchaRequest;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Actions that resolve an {account} with MapEntity, called directly (no database in the suite); access control is
 * covered by GameAccountOwnerRoutesTest and ElementagamesApiControllerTest.
 */
class ElementagamesControllersTest extends TestCase
{
    /** @var list<array{mixed, array<string, mixed>}> data and context given to the serializer */
    private array $serialized = [];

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

    private static function createUser(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private static function createAccount(int $id, User $user): ElementagamesAccount
    {
        $account = (new ElementagamesAccount())->setUser($user);
        (new \ReflectionProperty(ElementagamesAccount::class, 'id'))->setValue($account, $id);

        return $account;
    }

    public function testReloginPassesTheAccountToTheLogin(): void
    {
        $user = self::createUser(1);
        $account = self::createAccount(7, $user);
        $authService = $this->createMock(ElementagamesAuthService::class);
        $authService->expects($this->once())->method('startLogin')
            ->with($user, 'user@example.com', 'p4ssword', $account)
            ->willReturn(new LoginStepResult(LoginStepResult::STATUS_AUTHENTICATED, account: $account));
        $controller = new ApiAccountAuthController($authService);
        $this->attachContainer($controller);

        $response = $controller->reloginStart($user, $account, (new StartLoginRequest())->setEmail(' user@example.com ')->setPassword('p4ssword'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['gameProfiles'], $this->serialized[0][1][AbstractNormalizer::IGNORED_ATTRIBUTES], 'The step result does not embed the profiles');
    }

    public function testCaptchaSubmitPassesTheWidgetResult(): void
    {
        $user = self::createUser(1);
        $authService = $this->createMock(ElementagamesAuthService::class);
        $authService->expects($this->once())->method('submitCaptcha')
            ->with($user, 'login-session-1', ['ticket' => 'tr03-ticket', 'randstr' => '@abC'])
            ->willReturn(new LoginStepResult(LoginStepResult::STATUS_CAPTCHA_REQUIRED, 'login-session-1'));
        $controller = new ApiAccountAuthController($authService);
        $this->attachContainer($controller);

        $controller->loginCaptcha($user, (new SubmitCaptchaRequest())->setLoginSessionId('login-session-1')->setCaptcha(['ticket' => 'tr03-ticket', 'randstr' => '@abC']));

        self::assertInstanceOf(LoginStepResult::class, $this->serialized[0][0]);
        self::assertSame('login-session-1', $this->serialized[0][0]->getLoginSessionId());
    }

    public function testSyncReturnsTheProfilesOfTheAccount(): void
    {
        $account = self::createAccount(7, self::createUser(1));
        $sync = $this->createMock(ElementagamesProfileSyncService::class);
        $sync->expects($this->once())->method('syncProfiles')->with($account)
            ->willReturnCallback(static function (ElementagamesAccount $account): void {
                $account->addGameProfile((new ElementagamesGameProfile())->setGameUid('978000123456'));
            });
        $controller = new ApiAccountsController($this->createStub(EntityManagerInterface::class), $this->createStub(ElementagamesAccountRepository::class));
        $this->attachContainer($controller);

        $controller->apiAccountsSync($account, $sync);

        self::assertSame($account->getGameProfiles()->toArray(), $this->serialized[0][0]);
    }

    public function testARefusedSessionOnSyncReachesTheErrorHandler(): void
    {
        $sync = $this->createStub(ElementagamesProfileSyncService::class);
        $sync->method('syncProfiles')->willThrowException(new ElementagamesAuthException(apiCode: 28));
        $controller = new ApiAccountsController($this->createStub(EntityManagerInterface::class), $this->createStub(ElementagamesAccountRepository::class));
        $this->attachContainer($controller);

        try {
            $controller->apiAccountsSync(self::createAccount(7, self::createUser(1)), $sync);
            self::fail('Expected an ElementagamesAuthException.');
        } catch (ElementagamesAuthException $e) {
            self::assertSame(409, $e->getStatusCode(), 'Sent as a 409 by UserFacingHttpExceptionSubscriber');
        }
    }

    public function testDeleteRemovesTheAccount(): void
    {
        $account = self::createAccount(7, self::createUser(1));
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())->method('remove')->with($account);
        $entityManager->expects($this->once())->method('flush');
        $controller = new ApiAccountsController($entityManager, $this->createStub(ElementagamesAccountRepository::class));
        $this->attachContainer($controller);

        $controller->apiAccountsDelete($account);

        self::assertSame(['id' => 7], $this->serialized[0][0]);
    }

    public function testAProfileOfAnotherAccountIsNotFound(): void
    {
        $user = self::createUser(1);
        $profile = (new ElementagamesGameProfile())->setGameUid('978000123456');
        self::createAccount(8, $user)->addGameProfile($profile);
        $controller = new ApiGameProfilesController($this->createStub(EntityManagerInterface::class));
        $this->attachContainer($controller);

        $this->expectException(NotFoundHttpException::class);
        $controller->apiGameProfilesIdGet(self::createAccount(7, $user), $profile);
    }

    public function testSettingsAreDenormalizedIntoTheProfileAndFlushed(): void
    {
        $account = self::createAccount(7, self::createUser(1));
        $profile = (new ElementagamesGameProfile())->setGameId(1)->setGameUid('978000123456');
        $account->addGameProfile($profile);
        $denormalizer = $this->createMock(DenormalizerInterface::class);
        $denormalizer->expects($this->once())->method('denormalize')
            ->with(['active' => false], ElementagamesGameProfile::class, null, [AbstractNormalizer::OBJECT_TO_POPULATE => $profile])
            ->willReturn($profile);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())->method('flush');
        $controller = new ApiGameProfilesController($entityManager);
        $this->attachContainer($controller);

        $request = Request::create('/', 'PATCH', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"active":false}');
        $controller->apiGameProfilesUpdateSettings($request, $account, $profile, $denormalizer);

        self::assertSame($profile, $this->serialized[0][0]);
    }
}
