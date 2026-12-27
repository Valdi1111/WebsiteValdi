<?php

namespace App\Tests\KurogamesBundle\Service\Sdk;

use App\GamesBundle\Service\Status\LiveReadDeadline;
use App\KurogamesBundle\Exception\KurogamesAuthException;
use App\KurogamesBundle\Exception\KurogamesCaptchaRequiredException;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Exception\KurogamesRecordExpiredException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Model\ConveneUrl;
use App\KurogamesBundle\Service\Sdk\KurogamesSdkClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Protocol of the Kuro SDK as verified by a real login on 2026-11-28: the signature and password vectors below were
 * produced by the probe script of that login (a local file, not kept).
 */
class KurogamesSdkClientTest extends TestCase
{
    private const string DEVICE = '3F2504E0-4F89-11D3-9A0C-0305E82C3301';
    private const string SECRET_AUTO_TOKEN = 'AUTO-TOKEN-EXAMPLE';
    private const string SECRET_RECORD_ID = 'abcdef0123456789abcdef0123456789';
    private const string CONVENE_URL = 'https://aki-gm-resources-oversea.aki-game.net/aki/gacha/index.html#/record?svr_id=6eb2a235b30d05efd77bedb5cf60999e&player_id=600000001&lang=en&gacha_id=100003&gacha_type=1&svr_area=global&record_id='.self::SECRET_RECORD_ID.'&resources_id=917dfa695d6c6634ee4e972bb9168f6a&platform=PC';

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $requests = [];

    /** Collects every log line with its context, to check that no secret reaches the logs */
    private AbstractLogger $logger;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->requests = [];
        $this->logger = new class extends AbstractLogger {
            public string $output = '';

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->output .= $level.' '.$message.' '.json_encode($context, \JSON_UNESCAPED_UNICODE)."\n";
            }
        };
        $this->clock = new MockClock('2026-11-28 12:00:00');
    }

    /**
     * @param list<MockResponse|\Throwable> $responses
     */
    private function createClient(array $responses, ?LiveReadDeadline $deadline = null): KurogamesSdkClient
    {
        $mock = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
            $response = array_shift($responses);
            if ($response instanceof \Throwable) {
                throw $response;
            }
            self::assertNotNull($response, 'Unexpected request to '.$url);

            return $response;
        });

        return new KurogamesSdkClient($mock, $this->logger, $this->clock, $deadline);
    }

    private static function json(array $data, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($data, \JSON_UNESCAPED_UNICODE), ['http_code' => $status]);
    }

    /**
     * @return array<string, string>
     */
    private function form(int $index): array
    {
        parse_str((string) $this->requests[$index]['options']['body'], $form);

        return $form;
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(int $index): array
    {
        return json_decode((string) $this->requests[$index]['options']['body'], true, 512, \JSON_THROW_ON_ERROR);
    }

    private function logs(): string
    {
        return $this->logger->output;
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function scrambleVectors(): iterable
    {
        yield 'one char' => ['a', '==YQ'];
        yield 'three chars' => ['abc', 'JjYW'];
        yield 'padding' => ['hunter2!', 'VuaHVydGE=Mi'];
        yield 'long' => ['P@ssw0rd-very-long-123', 'BzUEcwc3QtcmVydm1seS5nb2EyLT==Mw'];
        yield 'multibyte' => ['àèìòù€', 'DDw6OsqMLDw7KCue==rA'];
        yield 'seventeen chars' => ['xyzxyzxyzxyzxyz12', 'l6eHl6eHl6eHl6eHl6eHI=MT'];
    }

    #[DataProvider('scrambleVectors')]
    public function testScrambleMatchesTheProbeVectors(string $password, string $expected): void
    {
        $this->assertSame($expected, KurogamesSdkClient::scramble($password));
    }

    /**
     * @return iterable<string, array{array<string, scalar|null>, string}>
     */
    public static function signVectors(): iterable
    {
        yield 'email login' => [[
            '__e__' => 1,
            'email' => 'player@example.com',
            'password' => 'VuaHVydGE=Mi',
            'deviceNum' => self::DEVICE,
            'client_id' => '7rxmydkibzzsf12om5asjnoo',
            'platform' => 'PC',
            'productId' => 'A1730',
            'productKey' => '5c063821193f41e09f1c4fdd7567dda3',
            'projectId' => 'G153',
            'redirect_uri' => 1,
            'response_type' => 'code',
            'sdkVersion' => '2.6.1',
            'channelId' => '240',
        ], '8f282968cd105a8f50c133868d44d6cb'];
        yield 'auto login' => [[
            'token' => self::SECRET_AUTO_TOKEN,
            'client_id' => '7rxmydkibzzsf12om5asjnoo',
            'deviceNum' => self::DEVICE,
            'sdkVersion' => '2.6.1',
            'productId' => 'A1730',
            'projectId' => 'G153',
            'redirect_uri' => 1,
            'response_type' => 'code',
            'channelId' => '171',
        ], '75ad5a9223d80f960a483cf489ee51ec'];
        yield 'get token' => [[
            'client_id' => '7rxmydkibzzsf12om5asjnoo',
            'client_secret' => '32gh5r0p35ullmxrzzwk40ly',
            'code' => 'LOGIN-CODE-EXAMPLE',
            'deviceNum' => self::DEVICE,
            'grant_type' => 'authorization_code',
            'productId' => 'A1725',
            'projectId' => 'G153',
            'redirect_uri' => 1,
        ], '55d86bf18d9078211415be569f61d022'];
        yield 'sign, market and null values are left out' => [[
            'deviceNum' => 'ABC',
            'access_token' => 'ACCESS',
            'productId' => 'A1725',
            'projectId' => 'G153',
            'channelId' => '171',
            'sign' => 'ignored',
            'market' => 'ignored',
            'nullField' => null,
        ], '519b2381e00a774db50176510dd6d687'];
    }

    /**
     * @param array<string, scalar|null> $form
     */
    #[DataProvider('signVectors')]
    public function testSignMatchesTheProbeVectors(array $form, string $expected): void
    {
        $this->assertSame($expected, KurogamesSdkClient::sign($form));
    }

    public function testGenerateDeviceNumIsAnUppercaseUuid(): void
    {
        $deviceNum = KurogamesSdkClient::generateDeviceNum();

        $this->assertMatchesRegularExpression('/^[0-9A-F]{8}-[0-9A-F]{4}-4[0-9A-F]{3}-[89AB][0-9A-F]{3}-[0-9A-F]{12}$/', $deviceNum);
        $this->assertNotSame($deviceNum, KurogamesSdkClient::generateDeviceNum());
    }

    public function testEmailLoginSendsTheSignedFormOfTheProbe(): void
    {
        $client = $this->createClient([self::json([
            'codes' => 0,
            'cuid' => 502000001,
            'code' => 'LOGIN-CODE',
            'autoToken' => 'NEW-AUTO-TOKEN',
            'username' => 'Rover',
            'loginType' => 13,
        ])]);

        $result = $client->emailLogin('player@example.com', 'hunter2!', self::DEVICE);

        $this->assertSame('502000001', $result->cuid);
        $this->assertSame('LOGIN-CODE', $result->code);
        $this->assertSame('NEW-AUTO-TOKEN', $result->autoToken);
        $this->assertSame('Rover', $result->username);
        $this->assertNull($result->email);

        $this->assertCount(1, $this->requests);
        $this->assertSame('POST', $this->requests[0]['method']);
        $this->assertSame('https://sdkapi.kurogame-service.com/sdkcom/v2/login/emailPwd.lg', $this->requests[0]['url']);
        $this->assertContains('Content-Type: application/x-www-form-urlencoded', $this->requests[0]['options']['headers']);
        $this->assertSame([
            '__e__' => '1',
            'email' => 'player@example.com',
            'password' => 'VuaHVydGE=Mi',
            'deviceNum' => self::DEVICE,
            'client_id' => '7rxmydkibzzsf12om5asjnoo',
            'platform' => 'PC',
            'productId' => 'A1730',
            'productKey' => '5c063821193f41e09f1c4fdd7567dda3',
            'projectId' => 'G153',
            'redirect_uri' => '1',
            'response_type' => 'code',
            'sdkVersion' => '2.6.1',
            'channelId' => '240',
            'sign' => '8f282968cd105a8f50c133868d44d6cb',
        ], $this->form(0));
    }

    public function testEmailLoginAsksForACaptchaThenSendsItOutsideTheSignature(): void
    {
        $client = $this->createClient([
            self::json(['codes' => 41000, 'msg' => 'captcha required']),
            self::json(['codes' => 0, 'cuid' => '502000001', 'code' => 'LOGIN-CODE', 'auto_token' => 'NEW-AUTO-TOKEN']),
        ]);

        try {
            $client->emailLogin('player@example.com', 'hunter2!', self::DEVICE);
            $this->fail('A captcha must be requested');
        } catch (KurogamesCaptchaRequiredException $e) {
            $this->assertSame(KurogamesCaptchaRequiredException::CODE_CAPTCHA_REQUIRED, $e->getApiCode());
        }

        $result = $client->emailLogin('player@example.com', 'hunter2!', self::DEVICE, [
            'captcha_output' => 'OUT',
            'gen_time' => '1795900000',
            'lot_number' => 'LOT',
            'pass_token' => 'PASS',
        ]);

        // "auto_token" is accepted as well as "autoToken"
        $this->assertSame('NEW-AUTO-TOKEN', $result->autoToken);

        $form = $this->form(1);
        $this->assertSame('OUT', $form['geetestCaptchaOutput']);
        $this->assertSame('1795900000', $form['geetestGenTime']);
        $this->assertSame('LOT', $form['geetestLotNumber']);
        $this->assertSame('PASS', $form['geetestPassToken']);
        // Same signature as without captcha: the captcha fields are not signed
        $this->assertSame('8f282968cd105a8f50c133868d44d6cb', $form['sign']);
    }

    public function testEmailLoginRefusedKeepsOnlyTheCode(): void
    {
        $client = $this->createClient([self::json(['codes' => 10001, 'msg' => 'Wrong password for player@example.com'])]);

        try {
            $client->emailLogin('player@example.com', 'hunter2!', self::DEVICE);
            $this->fail('The login must be refused');
        } catch (KurogamesException $e) {
            $this->assertSame(KurogamesException::class, $e::class);
            $this->assertSame(10001, $e->getApiCode());
            $this->assertStringNotContainsString('player@example.com', $e->getMessage());
            $this->assertStringNotContainsString('Wrong password', $e->getMessage());
        }

        $this->assertStringContainsString('10001', $this->logs());
        $this->assertStringNotContainsString('Wrong password', $this->logs());
        $this->assertStringNotContainsString('hunter2', $this->logs());
    }

    public function testEmailLoginWithoutSessionIsAnError(): void
    {
        $client = $this->createClient([self::json(['codes' => 0, 'cuid' => '502000001', 'autoToken' => 'NEW-AUTO-TOKEN'])]);

        $this->expectException(KurogamesException::class);
        $this->expectExceptionMessage('did not return a login session');
        $client->emailLogin('player@example.com', 'hunter2', self::DEVICE);
    }

    /**
     * auto.lg has already invalidated the token sent: the new one is returned even when the code is missing, so
     * the caller can save the rotation.
     */
    public function testAutoLoginWithoutCodeStillReturnsTheRotatedToken(): void
    {
        $client = $this->createClient([self::json(['codes' => 0, 'autoToken' => 'NEW-AUTO-TOKEN'])]);

        $result = $client->autoLogin(self::SECRET_AUTO_TOKEN, self::DEVICE);

        $this->assertSame('NEW-AUTO-TOKEN', $result->autoToken);
        $this->assertNull($result->code);
        $this->assertNull($result->cuid);
        $this->assertStringNotContainsString('NEW-AUTO-TOKEN', $this->logs());
    }

    public function testAutoLoginWithoutAutoTokenIsAnError(): void
    {
        $client = $this->createClient([self::json(['codes' => 0, 'cuid' => '502000001', 'code' => 'LOGIN-CODE'])]);

        $this->expectException(KurogamesException::class);
        $this->expectExceptionMessage('did not return a login session');
        $client->autoLogin(self::SECRET_AUTO_TOKEN, self::DEVICE);
    }

    public function testAutoLoginSendsTheSignedFormAndReturnsTheRotatedToken(): void
    {
        $client = $this->createClient([self::json(['cuid' => '502000001', 'code' => 'LOGIN-CODE', 'autoToken' => 'ROTATED-AUTO-TOKEN'])]);

        // No "codes" at all is a success
        $result = $client->autoLogin(self::SECRET_AUTO_TOKEN, self::DEVICE);

        $this->assertSame('ROTATED-AUTO-TOKEN', $result->autoToken);
        $this->assertSame('https://sdkapi.kurogame-service.com/sdkcom/v2/login/auto.lg', $this->requests[0]['url']);
        $this->assertSame([
            'token' => self::SECRET_AUTO_TOKEN,
            'client_id' => '7rxmydkibzzsf12om5asjnoo',
            'deviceNum' => self::DEVICE,
            'sdkVersion' => '2.6.1',
            'productId' => 'A1730',
            'projectId' => 'G153',
            'redirect_uri' => '1',
            'response_type' => 'code',
            'channelId' => '171',
            'sign' => '75ad5a9223d80f960a483cf489ee51ec',
        ], $this->form(0));
    }

    public function testRefusedAutoTokenIsAnAuthErrorWithoutSecrets(): void
    {
        $client = $this->createClient([self::json(['codes' => 20000, 'msg' => 'Invalid login status. Please log in again'])]);

        try {
            $client->autoLogin(self::SECRET_AUTO_TOKEN, self::DEVICE);
            $this->fail('The auto token must be refused');
        } catch (KurogamesAuthException $e) {
            $this->assertSame(20000, $e->getApiCode());
            $this->assertSame(409, $e->getStatusCode());
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString(self::SECRET_AUTO_TOKEN, $e->getMessage());
        }

        $this->assertStringContainsString('20000', $this->logs());
        $this->assertStringNotContainsString(self::SECRET_AUTO_TOKEN, $this->logs());
        $this->assertStringNotContainsString('Invalid login status', $this->logs());
    }

    public function testGetTokenSendsTheSignedForm(): void
    {
        $client = $this->createClient([self::json(['codes' => 0, 'access_token' => 'ACCESS-TOKEN', 'expires_in' => 259200])]);

        $token = $client->getToken('LOGIN-CODE-EXAMPLE', self::DEVICE);

        $this->assertSame('ACCESS-TOKEN', $token->accessToken);
        $this->assertSame(259200, $token->expiresIn);
        $this->assertSame('https://sdkapi.kurogame-service.com/sdkcom/v2/auth/getToken.lg', $this->requests[0]['url']);
        $this->assertSame([
            'client_id' => '7rxmydkibzzsf12om5asjnoo',
            'client_secret' => '32gh5r0p35ullmxrzzwk40ly',
            'code' => 'LOGIN-CODE-EXAMPLE',
            'deviceNum' => self::DEVICE,
            'grant_type' => 'authorization_code',
            'productId' => 'A1725',
            'projectId' => 'G153',
            'redirect_uri' => '1',
            'sign' => '55d86bf18d9078211415be569f61d022',
        ], $this->form(0));
    }

    public function testGenerateOauthCodeIsNotSigned(): void
    {
        $client = $this->createClient([self::json(['codes' => 0, 'oauthCode' => 'OAUTH-CODE'])]);

        $this->assertSame('OAUTH-CODE', $client->generateOauthCode('ACCESS-TOKEN', self::DEVICE));
        $this->assertSame('https://sdkapi.kurogame-service.com/sdkcom/v2/user/oauth/code/generate.lg', $this->requests[0]['url']);
        $this->assertSame([
            'access_token' => 'ACCESS-TOKEN',
            'client_id' => '7rxmydkibzzsf12om5asjnoo',
            'client_secret' => '32gh5r0p35ullmxrzzwk40ly',
            'deviceNum' => self::DEVICE,
            'productId' => 'A1725',
            'projectId' => 'G153',
            'redirect_uri' => '1',
            'scope' => 'launcher',
        ], $this->form(0));
    }

    public function testGenerateOauthCodeWithRefusedAccessTokenIsAnAuthError(): void
    {
        $client = $this->createClient([self::json(['codes' => 20000])]);

        $this->expectException(KurogamesAuthException::class);
        $client->generateOauthCode('ACCESS-TOKEN', self::DEVICE);
    }

    /**
     * While a page waits, only the calls that read are limited: "auto.lg" has already replaced the auto token when its
     * answer is late, so that answer must be awaited.
     */
    public function testOnlyTheReadCallsAreLimitedWhileAPageWaits(): void
    {
        $deadline = new LiveReadDeadline($this->clock);
        $client = $this->createClient([
            self::json(['codes' => 0, 'autoToken' => 'NEW-AUTO-TOKEN', 'code' => 'LOGIN-CODE']),
            self::json(['codes' => 0, 'access_token' => 'ACCESS-TOKEN', 'expires_in' => 259200]),
            self::json(['codes' => 0, 'oauthCode' => 'OAUTH-CODE']),
            self::json(['code' => 0, 'data' => ['Europe' => ['Base' => ['Name' => 'Rover']]]]),
            self::json(['codes' => 0, 'oauthCode' => 'OAUTH-CODE']),
        ], $deadline);

        $deadline->run(10, static function () use ($client): void {
            $client->autoLogin(self::SECRET_AUTO_TOKEN, self::DEVICE);
            $client->getToken('LOGIN-CODE', self::DEVICE);
            $client->generateOauthCode('ACCESS-TOKEN', self::DEVICE);
            $client->queryRole('OAUTH-CODE', '600000001', 'Europe');
        });
        $client->generateOauthCode('ACCESS-TOKEN', self::DEVICE);

        $this->assertEquals([0, 0, 10, 10, 0], array_map(static fn (array $request): float => $request['options']['max_duration'], $this->requests));
    }

    /**
     * @return iterable<string, array{MockResponse|\Throwable}>
     */
    public static function outages(): iterable
    {
        yield 'transport error' => [new TransportException('Could not resolve host for https://sdkapi.kurogame-service.com/?token='.self::SECRET_AUTO_TOKEN)];
        yield 'HTTP 502' => [new MockResponse('Bad Gateway', ['http_code' => 502])];
        yield 'HTTP 429' => [self::json(['codes' => 20000], 429)];
        yield 'not JSON' => [new MockResponse('<html>blocked</html>')];
        yield 'maintenance code' => [self::json(['codes' => 999, 'msg' => 'closed'])];
        yield 'maintenance message' => [self::json(['codes' => 20000, 'msg' => '服务器维护中'])];
    }

    #[DataProvider('outages')]
    public function testOutagesAreNotAuthErrors(MockResponse|\Throwable $response): void
    {
        $client = $this->createClient([$response]);

        try {
            $client->autoLogin(self::SECRET_AUTO_TOKEN, self::DEVICE);
            $this->fail('An outage must be reported');
        } catch (KurogamesUnavailableException $e) {
            $this->assertSame(502, $e->getStatusCode());
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString(self::SECRET_AUTO_TOKEN, $e->getMessage());
        }

        $this->assertStringNotContainsString(self::SECRET_AUTO_TOKEN, $this->logs());
    }

    public function testQueryPlayerInfoRetriesWhileTheLauncherIsPreparingTheData(): void
    {
        $client = $this->createClient([
            self::json(['code' => 1005, 'message' => 'retrying']),
            self::json(['code' => 0, 'data' => [
                // A region comes either as an object or as a JSON string
                'Europe' => json_encode(['roleId' => '600000001', 'roleName' => 'Rover', 'level' => 45, 'sex' => 0, 'headPhoto' => 82001102]),
                'Asia' => ['roleId' => 700000002, 'roleName' => 'Rover', 'level' => '12', 'headPhoto' => null],
                'America' => null,
                'SEA' => '{}',
            ]]),
        ]);

        $players = $client->queryPlayerInfo('OAUTH-CODE');

        $this->assertCount(2, $players);
        $this->assertSame(['Europe', '600000001', 'Rover', 45, '82001102'], [$players[0]->region, $players[0]->roleId, $players[0]->roleName, $players[0]->level, $players[0]->headPhoto]);
        $this->assertSame(['Asia', '700000002', 'Rover', 12, null], [$players[1]->region, $players[1]->roleId, $players[1]->roleName, $players[1]->level, $players[1]->headPhoto]);

        $this->assertCount(2, $this->requests);
        $this->assertSame('https://pc-launcher-sdk-api.kurogame.net/game/queryPlayerInfo', $this->requests[0]['url']);
        $this->assertContains('Content-Type: application/json', $this->requests[0]['options']['headers']);
        $this->assertSame(['oauthCode' => 'OAUTH-CODE'], $this->jsonBody(0));
        // One backoff of 0.5 s, taken on the injected clock
        $this->assertSame('12:00:00.500', $this->clock->now()->format('H:i:s.v'));
    }

    public function testLauncherGivesUpAfterFiveAttemptsWithBackoff(): void
    {
        $client = $this->createClient(array_fill(0, 5, self::json(['code' => 1005, 'message' => 'retrying'])));

        try {
            $client->queryRole('OAUTH-CODE', '600000001', 'Europe');
            $this->fail('The launcher must be reported unavailable');
        } catch (KurogamesUnavailableException $e) {
            $this->assertSame(1005, $e->getApiCode());
        }

        $this->assertCount(5, $this->requests);
        // 0.5 + 0.8 + 1.28 + 2.0 (capped) seconds between the five attempts
        $this->assertSame('12:00:04.580', $this->clock->now()->format('H:i:s.v'));
    }

    public function testQueryRoleReturnsTheDataOfTheRegion(): void
    {
        $base = ['Energy' => 120, 'MaxEnergy' => 240, 'EnergyRecoverTime' => 1795929163736, 'Liveness' => 60, 'LivenessMaxCount' => 100, 'WeeklyInstCount' => 3];
        $client = $this->createClient([self::json(['code' => 0, 'data' => ['Europe' => json_encode(['Base' => $base, 'BattlePass' => ['Level' => 0]])]])]);

        $role = $client->queryRole('OAUTH-CODE', '600000001', 'Europe');

        $this->assertSame($base, $role['Base']);
        $this->assertSame('https://pc-launcher-sdk-api.kurogame.net/game/queryRole', $this->requests[0]['url']);
        $this->assertSame(['oauthCode' => 'OAUTH-CODE', 'playerId' => 600000001, 'region' => 'Europe'], $this->jsonBody(0));
    }

    public function testQueryRoleWithoutDataIsAnError(): void
    {
        $client = $this->createClient([self::json(['code' => 0, 'data' => ['Asia' => '{}']])]);

        $this->expectException(KurogamesException::class);
        $client->queryRole('OAUTH-CODE', '600000001', 'Europe');
    }

    public function testLauncherMaintenanceIsAnOutage(): void
    {
        $client = $this->createClient([self::json(['code' => 999, 'message' => '维护'])]);

        $this->expectException(KurogamesUnavailableException::class);
        $client->queryPlayerInfo('OAUTH-CODE');
    }

    public function testLauncherErrorKeepsOnlyTheCode(): void
    {
        $client = $this->createClient([self::json(['code' => 500, 'message' => 'oauthCode OAUTH-CODE invalid'])]);

        try {
            $client->queryPlayerInfo('OAUTH-CODE');
            $this->fail('The launcher error must be reported');
        } catch (KurogamesException $e) {
            $this->assertNotInstanceOf(KurogamesAuthException::class, $e);
            $this->assertNotInstanceOf(KurogamesUnavailableException::class, $e);
            $this->assertSame(500, $e->getApiCode());
            $this->assertStringNotContainsString('OAUTH-CODE', $e->getMessage());
        }

        $this->assertStringNotContainsString('OAUTH-CODE', $this->logs());
    }

    public function testQueryConveneRecordsPostsTheUrlParameters(): void
    {
        $records = [
            ['cardPoolType' => 'Resonators Accurate Modulation', 'resourceId' => 21030013, 'qualityLevel' => 3, 'resourceType' => 'Weapon', 'name' => 'Pistols of Night', 'count' => 1, 'time' => '2026-10-01 19:18:44'],
            ['cardPoolType' => 'Resonators Accurate Modulation', 'resourceId' => 1601, 'qualityLevel' => 4, 'resourceType' => 'Resonator', 'name' => 'Taoqi', 'count' => 1, 'time' => '2026-10-01 19:18:23'],
        ];
        $client = $this->createClient([self::json(['code' => 0, 'message' => 'success', 'data' => $records])]);

        $this->assertSame($records, $client->queryConveneRecords(ConveneUrl::fromString(self::CONVENE_URL), 1));

        $this->assertSame('POST', $this->requests[0]['method']);
        $this->assertSame('https://gmserver-api.aki-game2.net/gacha/record/query', $this->requests[0]['url']);
        $this->assertSame([
            'playerId' => '600000001',
            // cardPoolId is the resources_id of the URL
            'cardPoolId' => '917dfa695d6c6634ee4e972bb9168f6a',
            'cardPoolType' => 1,
            'serverId' => '6eb2a235b30d05efd77bedb5cf60999e',
            'languageCode' => 'en',
            'recordId' => self::SECRET_RECORD_ID,
        ], $this->jsonBody(0));
    }

    public function testEmptyConveneHistory(): void
    {
        $client = $this->createClient([self::json(['code' => 0, 'message' => 'success', 'data' => []])]);

        $this->assertSame([], $client->queryConveneRecords(ConveneUrl::fromString(self::CONVENE_URL), 13));
    }

    public function testExpiredRecordId(): void
    {
        $client = $this->createClient([self::json(['code' => -1, 'message' => '请求游戏获取日志异常!'])]);

        try {
            $client->queryConveneRecords(ConveneUrl::fromString(self::CONVENE_URL), 1);
            $this->fail('The record id must be reported expired');
        } catch (KurogamesRecordExpiredException $e) {
            $this->assertSame(-1, $e->getApiCode());
            $this->assertStringNotContainsString(self::SECRET_RECORD_ID, $e->getMessage());
        }

        $this->assertStringNotContainsString(self::SECRET_RECORD_ID, $this->logs());
    }

    public function testConveneRecordsOutageAndUnknownCode(): void
    {
        $client = $this->createClient([new MockResponse('', ['http_code' => 503]), self::json(['code' => 7, 'message' => 'nope'])]);
        $url = ConveneUrl::fromString(self::CONVENE_URL);

        try {
            $client->queryConveneRecords($url, 1);
            $this->fail('An outage must be reported');
        } catch (KurogamesUnavailableException) {
        }

        try {
            $client->queryConveneRecords($url, 1);
            $this->fail('An error must be reported');
        } catch (KurogamesException $e) {
            $this->assertSame(KurogamesException::class, $e::class);
            $this->assertSame(7, $e->getApiCode());
        }

        $this->assertStringNotContainsString(self::SECRET_RECORD_ID, $this->logs());
    }
}
