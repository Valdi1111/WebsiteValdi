<?php

namespace App\Tests\KurogamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Auth\LoginStepResult;
use App\KurogamesBundle\Command\KurogamesFetchGameProfilesCommand;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Model\Auth\KurogamesLoginStepResult;
use App\KurogamesBundle\Model\Auth\StartLoginRequest;
use App\KurogamesBundle\Service\KurogamesAuthService;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * Wiring of the account API with the real container: routes, request DTO, serialized shapes and services.
 */
class KurogamesAccountApiWiringTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function provideRoutes(): iterable
    {
        yield 'login start' => ['kurogames_api_kurogames_accounts_auth_login_start', ['POST'], '/api/kurogames/accounts/login/start'];
        yield 'login captcha' => ['kurogames_api_kurogames_accounts_auth_login_captcha', ['POST'], '/api/kurogames/accounts/login/captcha'];
        yield 'geetest frame' => ['kurogames_api_kurogames_accounts_auth_geetest_frame', ['GET'], '/api/kurogames/accounts/login/geetest-frame'];
        yield 'relogin start' => ['kurogames_api_kurogames_accounts_auth_relogin_start', ['POST'], '/api/kurogames/accounts/{account}/relogin/start'];
        yield 'sync' => ['kurogames_api_kurogames_accounts_sync', ['POST'], '/api/kurogames/accounts/{account}/sync'];
    }

    /**
     * @param list<string> $methods
     */
    #[DataProvider('provideRoutes')]
    public function testRouteExists(string $name, array $methods, string $path): void
    {
        $route = static::getContainer()->get('router')->getRouteCollection()->get($name);

        $this->assertNotNull($route, "Route $name is missing");
        $this->assertSame($path, $route->getPath());
        $this->assertSame($methods, $route->getMethods());
    }

    public function testServicesAreWired(): void
    {
        $container = static::getContainer();

        $this->assertInstanceOf(KurogamesAuthService::class, $container->get(KurogamesAuthService::class));
        $this->assertInstanceOf(KurogamesFetchGameProfilesCommand::class, $container->get(KurogamesFetchGameProfilesCommand::class));
    }

    public function testStartLoginRequestIsMappedAndValidated(): void
    {
        $container = static::getContainer();
        $serializer = $container->get('serializer');
        $validator = $container->get('validator');

        $request = $serializer->deserialize('{"email":"rover@example.com","password":"pwd123"}', StartLoginRequest::class, 'json');
        $this->assertSame(['rover@example.com', 'pwd123'], [$request->email, $request->password]);
        $this->assertCount(0, $validator->validate($request));

        $this->assertCount(2, $validator->validate($serializer->deserialize('{}', StartLoginRequest::class, 'json')), 'Email and password are required');
        $this->assertCount(1, $validator->validate(new StartLoginRequest('not-an-email', 'pwd123')));
    }

    public function testLoginResultExposesTheAccountWithoutItsCredentials(): void
    {
        $user = new User();
        $account = (new KurogamesAccount())
            ->setUser($user)
            ->setAccountUid('502000001')
            ->setEmail('rover@example.com')
            ->setAutoToken('SECRET-AUTO-TOKEN')
            ->setAccessToken('SECRET-ACCESS-TOKEN')
            ->setDeviceNum('3F2504E0-4F89-11D3-9A0C-0305E82C3301')
            ->setTokenExpiresAt(new \DateTimeImmutable('2026-12-01 12:00:00'))
            ->setLastTokenRefreshedAt(new \DateTimeImmutable('2026-11-28 12:00:00'))
            ->setTokenRefreshFailed(true)
            ->addGameProfile((new KurogamesGameProfile())->setGameUid('600123456')->setGameId(3));

        $serializer = static::getContainer()->get('serializer');

        // List of accounts (GET /accounts): the account card reads these fields
        $json = $serializer->serialize($account, 'json');
        $data = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame('rover@example.com', $data['email']);
        $this->assertTrue($data['token_refresh_failed']);
        $this->assertTrue($data['has_token']);
        $this->assertStringStartsWith('2026-11-28T12:00:00', $data['last_token_refreshed_at']);
        $this->assertStringStartsWith('2026-12-01T12:00:00', $data['token_expires_at']);
        $this->assertCount(1, $data['game_profiles']);
        $this->assertSame('600123456', $data['game_profiles'][0]['game_uid']);
        foreach (['SECRET-AUTO-TOKEN', 'SECRET-ACCESS-TOKEN', '502000001', '3F2504E0-4F89-11D3-9A0C-0305E82C3301'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        foreach (['auto_token', 'access_token', 'account_uid', 'device_num', 'user'] as $field) {
            $this->assertArrayNotHasKey($field, $data);
        }

        // Login step result, as the auth controller serializes it
        $result = new KurogamesLoginStepResult(LoginStepResult::STATUS_AUTHENTICATED, account: $account, message: 'ok', created: true);
        $json = $serializer->serialize($result, 'json', [AbstractNormalizer::IGNORED_ATTRIBUTES => ['gameProfiles']]);
        $data = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame('authenticated', $data['status']);
        $this->assertSame('rover@example.com', $data['account']['email']);
        $this->assertArrayNotHasKey('created', $data, 'The flag only drives the HTTP status');
        $this->assertStringNotContainsString('SECRET-', $json);

        $captcha = new KurogamesLoginStepResult(LoginStepResult::STATUS_CAPTCHA_REQUIRED, loginSessionId: 'sess-1', captcha: ['version' => 4]);
        $data = json_decode($serializer->serialize($captcha, 'json'), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame('captcha_required', $data['status']);
        $this->assertSame('sess-1', $data['login_session_id']);
        $this->assertSame(['version' => 4], $data['captcha']);
    }
}
