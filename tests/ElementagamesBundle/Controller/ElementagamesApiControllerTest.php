<?php

namespace App\Tests\ElementagamesBundle\Controller;

use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Repository\ElementagamesAccountRepository;
use App\ElementagamesBundle\Service\Sdk\ElementaSdkClient;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use App\Tests\ElementagamesBundle\Fixtures\FakeElementaServer;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Elementa Games API through the whole HTTP stack (firewall, IsGranted, MapRequestPayload, error subscribers), without
 * a database: the SDK client of the container talks to a fake Elementa server and the account repository is a stub.
 *
 * The {account} routes resolve their account with MapEntity, which needs the database: their owner check is covered
 * by GameAccountOwnerRoutesTest, the services behind them by the service tests.
 */
class ElementagamesApiControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private FakeElementaServer $server;

    /** @var list<ElementagamesAccount> accounts of the logged-in user */
    private array $accounts = [];

    protected function setUp(): void
    {
        $this->roles['ROLE_USER_GAMES'] = self::role('ROLE_USER_GAMES', 'Games', 'Games');
        $this->roles['ROLE_USER_ELEMENTAGAMES'] = self::role('ROLE_USER_ELEMENTAGAMES', 'Elementa Games', 'Games');
        $this->server = new FakeElementaServer();
    }

    /**
     * @param list<string>|null $roles roles of the logged-in user, null for an anonymous client
     */
    private function createElementaClient(?array $roles = ['ROLE_USER_GAMES', 'ROLE_USER_ELEMENTAGAMES']): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $container = static::getContainer();

        // Every login API call goes to the fake server, never to Elementa
        $container->set(ElementaSdkClient::class, $this->server->client());

        $repository = $this->createStub(ElementagamesAccountRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $repository->method('findBy')->willReturnCallback(fn (): array => $this->accounts);
        $container->set(ElementagamesAccountRepository::class, $repository);

        if ($roles !== null) {
            $this->logIn($client, $this->createUser($roles));
        }

        return $client;
    }

    private static function api(string $path): string
    {
        return self::url('games.domain_name', '/api/elementagames' . $path);
    }

    private static function startLogin(KernelBrowser $client, string $email = 'user@example.com', string $password = 'p4ssword'): void
    {
        $client->jsonRequest('POST', self::api('/accounts/login/start'), ['email' => $email, 'password' => $password]);
    }

    public function testAnonymousRequestsAreRefused(): void
    {
        $client = $this->createElementaClient(null);

        $client->request('GET', self::api('/accounts'));
        $this->assertResponseStatusCodeSame(401);

        self::startLogin($client);
        $this->assertResponseStatusCodeSame(401);

        $client->request('GET', self::api('/accounts/login/captcha-frame?login_session_id=f47ac10b-58cc-4372-a567-0e02b2c3d479'));
        $this->assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
        self::assertSame([], $this->server->requests);
    }

    public function testUsersWithoutTheElementaRoleAreRefused(): void
    {
        $client = $this->createElementaClient(['ROLE_USER_GAMES']);

        $client->request('GET', self::api('/accounts'));
        $this->assertResponseStatusCodeSame(403);

        self::startLogin($client);
        $this->assertResponseStatusCodeSame(403);
        self::assertSame([], $this->server->requests, 'Elementa is never called');
    }

    public function testTheCaptchaFrameNeedsALoginSessionId(): void
    {
        $client = $this->createElementaClient();

        $client->request('GET', self::api('/accounts/login/captcha-frame'));
        $this->assertResponseStatusCodeSame(400);
        self::assertStringContainsString('Missing login_session_id parameter.', (string) $client->getResponse()->getContent());

        $client->request('GET', self::api('/accounts/login/captcha-frame?login_session_id=%20'));
        $this->assertResponseStatusCodeSame(400);
    }

    public function testTheCaptchaFrameOfAnUnknownLoginSessionIsABadRequest(): void
    {
        $client = $this->createElementaClient();

        $client->request('GET', self::api('/accounts/login/captcha-frame?login_session_id=f47ac10b-58cc-4372-a567-0e02b2c3d479'));

        $this->assertResponseStatusCodeSame(400);
        self::assertStringContainsString('Login session expired, please start again.', (string) $client->getResponse()->getContent());
    }

    public function testAnInvalidEmailIsRefusedBeforeCallingElementa(): void
    {
        $client = $this->createElementaClient();

        self::startLogin($client, 'not-an-email', '');

        $this->assertResponseStatusCodeSame(422);
        self::assertSame([], $this->server->requests);
    }

    public function testCaptchaStepFromTheLoginToTheFrame(): void
    {
        $this->server->answer(1030, ['verifierType' => 'tianyuIntl']);
        $client = $this->createElementaClient();

        self::startLogin($client, ' User@Example.com ');

        $this->assertResponseIsSuccessful();
        $json = self::jsonResponse($client);
        self::assertSame('captcha_required', $json['status']);
        self::assertSame(['provider' => 'tencent', 'app_id' => '189907502'], $json['captcha']);
        self::assertIsString($json['login_session_id']);
        self::assertNull($json['account']);
        $extraParams = json_decode($this->server->requests[0]['payload']['extraParams'], true);
        self::assertSame('user@example.com', $extraParams['account']);

        $client->request('GET', self::api('/accounts/login/captcha-frame?login_session_id=' . $json['login_session_id']));

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('const appId = "189907502";', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('TJNCaptcha-global.js', (string) $client->getResponse()->getContent());

        // A fallback ticket of the widget is refused without a new login attempt
        $client->jsonRequest('POST', self::api('/accounts/login/captcha'), [
            'login_session_id' => $json['login_session_id'],
            'captcha' => ['ticket' => 'trerror_1001_189907502_1766052000', 'randstr' => ''],
        ]);
        $this->assertResponseStatusCodeSame(400);
        self::assertStringContainsString('The captcha could not load correctly', (string) $client->getResponse()->getContent());
        self::assertCount(1, $this->server->requests);
    }

    public function testACaptchaSubmitOfAnExpiredLoginSessionIsABadRequest(): void
    {
        $client = $this->createElementaClient();

        $client->jsonRequest('POST', self::api('/accounts/login/captcha'), [
            'login_session_id' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479',
            'captcha' => ['ticket' => 'tr03-ticket', 'randstr' => '@abC'],
        ]);

        $this->assertResponseStatusCodeSame(400);
        self::assertStringContainsString('Login session expired, please start again.', (string) $client->getResponse()->getContent());
        self::assertSame([], $this->server->requests);
    }

    public function testAWrongPasswordIsAUserFacingError(): void
    {
        $this->server->answer(45, message: 'PASSWORD_ERROR');
        $client = $this->createElementaClient();

        self::startLogin($client);

        $this->assertResponseStatusCodeSame(422);
        self::assertSame('Wrong email address or password.', self::jsonResponse($client)['detail']);
    }

    public function testAnOutageIsABadGateway(): void
    {
        $this->server->respond(new MockResponse('<html>Service Unavailable</html>', ['http_code' => 503]));
        $client = $this->createElementaClient();

        self::startLogin($client);

        $this->assertResponseStatusCodeSame(502);
        self::assertSame('Elementa Games could not be reached, please try again later.', self::jsonResponse($client)['detail']);
    }

    public function testTheAccountListHasNoSessionSecret(): void
    {
        $account = (new ElementagamesAccount())
            ->setAccountUid('880000000001')
            ->setEmail('user@example.com')
            ->setChannelToken('secret-channel-token')
            ->setHeiToken('secret-hei-token')
            ->setUdid('secret-udid')
            ->setTokenRefreshFailed(true);
        (new \ReflectionProperty(ElementagamesAccount::class, 'id'))->setValue($account, 7);
        $account->addGameProfile((new ElementagamesGameProfile())->setGameId(1)->setGameBiz('sp')->setGameName('Silver Palace')->setGameUid('978000123456'));
        $this->accounts = [$account];
        $client = $this->createElementaClient();

        $client->request('GET', self::api('/accounts'));

        $this->assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('secret-', $content);
        $json = self::jsonResponse($client);
        self::assertCount(1, $json);
        self::assertSame(7, $json[0]['id']);
        self::assertTrue($json[0]['token_refresh_failed']);
        self::assertSame('978000123456', $json[0]['game_profiles'][0]['game_uid']);
        self::assertTrue($json[0]['game_profiles'][0]['supports_pulls']);
        self::assertTrue($json[0]['game_profiles'][0]['supports_code_redeem']);
    }
}
