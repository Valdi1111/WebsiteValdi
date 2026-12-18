<?php

namespace App\Tests\ElementagamesBundle\Service\Sdk;

use App\ElementagamesBundle\Exception\ElementagamesApiException;
use App\ElementagamesBundle\Exception\ElementagamesAuthException;
use App\ElementagamesBundle\Exception\ElementagamesCaptchaRequiredException;
use App\ElementagamesBundle\Exception\ElementagamesUnavailableException;
use App\ElementagamesBundle\Model\Sdk\ElementaSession;
use App\ElementagamesBundle\Service\Sdk\ElementaEnvelopeCipher;
use App\ElementagamesBundle\Service\Sdk\ElementaSdkClient;
use App\Tests\ElementagamesBundle\Fixtures\FakeElementaServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Elementa passport login API through a fake server that opens the envelope as the real one does: the payloads are
 * asserted after decryption, and the answers come back encrypted with the key of their request.
 */
class ElementaSdkClientTest extends TestCase
{
    private const string UDID = '0f8fad5b-d9cb-469f-a165-70867728950e';

    private FakeElementaServer $server;

    protected function setUp(): void
    {
        $this->server = new FakeElementaServer();
    }

    private static function session(): ElementaSession
    {
        return new ElementaSession('stored-channel-token', 'stored-hei-token', self::UDID);
    }

    /**
     * @return array<string, mixed> decrypted payload of the only request
     */
    private function onlyPayload(): array
    {
        self::assertCount(1, $this->server->requests);

        return $this->server->requests[0]['payload'];
    }

    public function testWebLoginSendsTheEmailPasswordPayloadOfTheGlobalSite(): void
    {
        $this->server->answer(0, FakeElementaServer::sessionData());

        $this->server->client()->webLogin('  User@Example.COM ', 's3cret/pässword', self::UDID);

        $request = $this->server->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://login.elementagames.com/v3/api/v3/webLogin', $request['url']);

        $payload = $this->onlyPayload();
        $extraParams = json_decode($payload['extraParams'], true, 512, JSON_THROW_ON_ERROR);
        unset($payload['extraParams']);
        self::assertSame([
            'platform' => 'jssdk_passport_silverwebglobal',
            'channelAppId' => '',
            'channelUid' => '',
            'channelToken' => '',
            'subChannelName' => 'onekey',
            'appId' => 'silver',
            'serverNode' => 'SG',
            'deviceModel' => 'WebsiteValdi',
            'deviceBrand' => 'Silver Palace Integration',
            'channelName' => 'email',
            'udid' => self::UDID,
        ], $payload, 'No captcha fields without a solved captcha');
        self::assertSame([
            'account' => 'user@example.com',
            'password' => 's3cret/pässword',
            'sub_channel' => 'web2',
            'jssdkPlatform' => 'jssdk_passport_silverwebglobal',
        ], $extraParams);
        self::assertIsString($this->server->requests[0]['payload']['extraParams'], 'extraParams is a JSON string, not an object');
    }

    public function testRequestsCarryTheEnvelopeHeaders(): void
    {
        $this->server->answer(0, FakeElementaServer::sessionData());

        $this->server->client()->webLogin('user@example.com', 'password', self::UDID);

        $headers = $this->server->requests[0]['headers'];
        self::assertSame('login_email_password', $headers['lys-pagesource']);
        self::assertSame('true', $headers['lys-request-base64encoded']);
        self::assertSame('web', $headers['lys-service']);
        self::assertSame(self::UDID, $headers['sdk-udid']);
        self::assertStringStartsWith('application/json', $headers['content-type']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $headers['lys-traceid']);
        self::assertNotSame('', $headers['lys-client-pub']);
        // The password never travels in clear
        self::assertStringNotContainsString('password', $this->server->requests[0]['body']);
        self::assertStringNotContainsString('user@example.com', (string) base64_decode($this->server->requests[0]['body']));
    }

    public function testEveryRequestHasItsOwnKeyAndTraceButTheSameSdkSession(): void
    {
        $this->server->answer(0, FakeElementaServer::sessionData())->answer(0, ['list' => []]);
        $client = $this->server->client();

        $client->fetchCurrentToken(self::session());
        $client->queryRoles(self::session());

        [$first, $second] = $this->server->requests;
        self::assertNotSame($first['headers']['lys-client-pub'], $second['headers']['lys-client-pub']);
        self::assertNotSame($first['key'], $second['key']);
        self::assertNotSame($first['headers']['lys-traceid'], $second['headers']['lys-traceid']);
        self::assertSame($first['headers']['lys-sessionid'], $second['headers']['lys-sessionid']);
        self::assertArrayNotHasKey('lys-pagesource', $first['headers'], 'Only the login names its page');
    }

    public function testWebLoginWithASolvedCaptchaSendsTheTencentTokenInCamelCase(): void
    {
        $this->server->answer(0, FakeElementaServer::sessionData());

        $this->server->client()->webLogin('user@example.com', 'password', self::UDID, ['ticket' => 'tr03-ticket', 'randstr' => '@abC']);

        $payload = $this->onlyPayload();
        self::assertSame('tianyuIntl', $payload['verifierType']);
        self::assertSame(['ticket' => 'tr03-ticket', 'randStr' => '@abC'], $payload['captchaToken']);
        self::assertSame(self::UDID, $payload['udid']);
    }

    public function testWebLoginReturnsTheSessionOfTheEncryptedAnswer(): void
    {
        $this->server->answer(0, FakeElementaServer::sessionData(expireTimeMs: 1_798_675_200_123));

        $result = $this->server->client()->webLogin('user@example.com', 'password', self::UDID);

        self::assertSame('channel-token-1', $result->channelToken);
        self::assertSame('hei-token-1', $result->heiToken);
        self::assertSame('880000000001', $result->passportId);
        self::assertSame('sdk-uid-1', $result->sdkUid);
        self::assertSame(1_798_675_200, $result->expiresAt?->getTimestamp(), 'expireTime is in milliseconds');
        self::assertSame(date_default_timezone_get(), $result->expiresAt?->getTimezone()->getName(), 'Stored as local time in DATETIME columns');
    }

    public function testTheEncryptedFieldMayBeRet(): void
    {
        $this->server->answer(0, FakeElementaServer::sessionData(), field: 'ret');

        self::assertSame('880000000001', $this->server->client()->webLogin('user@example.com', 'password', self::UDID)->passportId);
    }

    public function testPlainJsonAnswerFieldsAreReadAsTheyAre(): void
    {
        $this->server
            ->respond(new MockResponse(json_encode(['code' => 0, 'data' => FakeElementaServer::sessionData(passportId: '880000000002')])))
            ->respond(new MockResponse(json_encode(['code' => 0, 'data' => json_encode(FakeElementaServer::sessionData(passportId: '880000000003'))])));
        $client = $this->server->client();

        self::assertSame('880000000002', $client->webLogin('user@example.com', 'password', self::UDID)->passportId, 'data as an object');
        self::assertSame('880000000003', $client->webLogin('user@example.com', 'password', self::UDID)->passportId, 'data as a JSON string');
    }

    public function testWebLoginWithoutASessionInTheAnswerFails(): void
    {
        $this->server->answer(0, ['channelToken' => 'channel-token-1', 'heiToken' => 'hei-token-1']);

        $this->expectException(ElementagamesApiException::class);
        $this->expectExceptionMessage('did not return a session');
        $this->server->client()->webLogin('user@example.com', 'password', self::UDID);
    }

    public function testCaptchaRequiredCarriesTheVerifierType(): void
    {
        $this->server->answer(1030, ['verifierType' => 'tianyuIntl'], message: 'need captcha');

        try {
            $this->server->client()->webLogin('user@example.com', 'password', self::UDID);
            self::fail('Expected an ElementagamesCaptchaRequiredException.');
        } catch (ElementagamesCaptchaRequiredException $e) {
            self::assertSame('tianyuIntl', $e->getVerifierType());
            self::assertSame(1030, $e->getApiCode());
            self::assertSame(422, $e->getStatusCode());
        }
    }

    public function testCaptchaRequiredWithoutDataHasNoVerifierType(): void
    {
        $this->server->answer(1030);

        try {
            $this->server->client()->webLogin('user@example.com', 'password', self::UDID);
            self::fail('Expected an ElementagamesCaptchaRequiredException.');
        } catch (ElementagamesCaptchaRequiredException $e) {
            self::assertNull($e->getVerifierType());
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideInvalidSessionCodes(): iterable
    {
        foreach ([5, 28, 90, 91, 1028, 1033] as $code) {
            yield 'code ' . $code => [$code];
        }
    }

    #[DataProvider('provideInvalidSessionCodes')]
    public function testInvalidSessionCodesAreAuthErrors(int $code): void
    {
        $this->server->answer($code, message: 'VALIDATE_TOKEN_ERROR');

        try {
            $this->server->client()->fetchCurrentToken(self::session());
            self::fail('Expected an ElementagamesAuthException.');
        } catch (ElementagamesAuthException $e) {
            self::assertSame($code, $e->getApiCode());
            self::assertSame(409, $e->getStatusCode());
            self::assertSame('The Elementa Games session is no longer valid, please log in again.', $e->getMessage());
        }
    }

    #[DataProvider('provideInvalidSessionCodes')]
    public function testInvalidSessionCodesOnTheRoleListAreAuthErrors(int $code): void
    {
        $this->server->answer($code);

        $this->expectException(ElementagamesAuthException::class);
        $this->server->client()->queryRoles(self::session());
    }

    /**
     * A login has no session yet: these codes must not tell the user that "the session is no longer valid".
     */
    #[DataProvider('provideInvalidSessionCodes')]
    public function testInvalidSessionCodesOnTheLoginAreGenericErrors(int $code): void
    {
        $this->server->answer($code);

        try {
            $this->server->client()->webLogin('user@example.com', 'password', self::UDID);
            self::fail('Expected an ElementagamesApiException.');
        } catch (ElementagamesApiException $e) {
            self::assertNotInstanceOf(ElementagamesAuthException::class, $e);
            self::assertSame(sprintf('Elementa Games request failed (code %d).', $code), $e->getMessage());
            self::assertSame($code, $e->getApiCode());
        }
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function provideLoginRefusals(): iterable
    {
        yield 'account not found' => [40, 'No Elementa Games account uses this email address.'];
        yield 'wrong password' => [45, 'Wrong email address or password.'];
    }

    #[DataProvider('provideLoginRefusals')]
    public function testLoginRefusalsHaveUserFacingMessages(int $code, string $message): void
    {
        $this->server->answer($code, message: 'raw server message');

        try {
            $this->server->client()->webLogin('user@example.com', 'password', self::UDID);
            self::fail('Expected an ElementagamesApiException.');
        } catch (ElementagamesApiException $e) {
            self::assertNotInstanceOf(ElementagamesAuthException::class, $e);
            self::assertSame($message, $e->getMessage());
            self::assertSame($code, $e->getApiCode());
            self::assertSame(422, $e->getStatusCode());
        }
    }

    #[DataProvider('provideLoginRefusals')]
    public function testLoginCodesMeanNothingSpecialOutsideTheLogin(int $code, string $loginMessage): void
    {
        $this->server->answer($code);

        try {
            $this->server->client()->fetchCurrentToken(self::session());
            self::fail('Expected an ElementagamesApiException.');
        } catch (ElementagamesApiException $e) {
            self::assertNotInstanceOf(ElementagamesAuthException::class, $e);
            self::assertSame(sprintf('Elementa Games request failed (code %d).', $code), $e->getMessage());
            self::assertNotSame($loginMessage, $e->getMessage());
        }
    }

    public function testRiskControlRefusalTellsToSignInOnTheOfficialSite(): void
    {
        $this->server->answer(1062);

        $this->expectException(ElementagamesApiException::class);
        $this->expectExceptionMessage('Sign in once on the official website');
        $this->server->client()->webLogin('user@example.com', 'password', self::UDID);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function provideUnavailableAnswers(): iterable
    {
        yield 'HTTP 500' => [new MockResponse('{"code":0}', ['http_code' => 500])];
        yield 'HTTP 503 HTML' => [new MockResponse('<html>Service Unavailable</html>', ['http_code' => 503])];
        yield 'HTTP 429' => [new MockResponse('{"code":0}', ['http_code' => 429])];
        yield 'not JSON' => [new MockResponse('<html>maintenance</html>')];
        yield 'JSON scalar' => [new MockResponse('"ok"')];
        yield 'transport error' => [new MockResponse('', ['error' => 'Could not resolve host: login.elementagames.com'])];
    }

    #[DataProvider('provideUnavailableAnswers')]
    public function testOutagesAreUnavailable(MockResponse $response): void
    {
        $this->server->respond($response);

        try {
            $this->server->client()->fetchCurrentToken(self::session());
            self::fail('Expected an ElementagamesUnavailableException.');
        } catch (ElementagamesUnavailableException $e) {
            self::assertSame(502, $e->getStatusCode());
            self::assertNull($e->getPrevious(), 'The transport error may carry the request: never chained');
            self::assertStringNotContainsString('stored-channel-token', $e->getMessage());
        }
    }

    public function testAnHttpErrorWithoutCodeIsABadGatewayApiError(): void
    {
        $this->server->respond(new MockResponse('{"message":"Bad Request"}', ['http_code' => 400]));

        try {
            $this->server->client()->queryRoles(self::session());
            self::fail('Expected an ElementagamesApiException.');
        } catch (ElementagamesApiException $e) {
            self::assertNotInstanceOf(ElementagamesUnavailableException::class, $e);
            self::assertSame(502, $e->getStatusCode());
            self::assertSame('Elementa Games request failed (HTTP 400).', $e->getMessage());
        }
    }

    public function testAnHttpErrorWithAnInvalidSessionCodeIsStillAnAuthError(): void
    {
        $this->server->respond(new MockResponse('{"code":28,"message":"VALIDATE_TOKEN_ERROR"}', ['http_code' => 401]));

        $this->expectException(ElementagamesAuthException::class);
        $this->server->client()->queryRoles(self::session());
    }

    public function testFetchCurrentTokenSendsTheStoredSession(): void
    {
        $this->server->answer(0, FakeElementaServer::sessionData('stored-channel-token', 'stored-hei-token'));

        $this->server->client()->fetchCurrentToken(self::session());

        self::assertSame('https://login.elementagames.com/v3/api/v3/fetchCurrentToken', $this->server->requests[0]['url']);
        self::assertSame([
            'appId' => 'silver',
            'channelToken' => 'stored-channel-token',
            'heiToken' => 'stored-hei-token',
            'udid' => self::UDID,
        ], $this->onlyPayload());
        self::assertSame(self::UDID, $this->server->requests[0]['headers']['sdk-udid']);
    }

    public function testFetchCurrentTokenReturnsTheTokensAndExpiryOfTheAnswer(): void
    {
        $this->server->answer(0, FakeElementaServer::sessionData('rotated-channel-token', 'rotated-hei-token', expireTimeMs: 1_801_267_200_000));

        $result = $this->server->client()->fetchCurrentToken(self::session());

        self::assertSame('rotated-channel-token', $result->channelToken);
        self::assertSame('rotated-hei-token', $result->heiToken);
        self::assertSame('880000000001', $result->passportId);
        self::assertSame(1_801_267_200, $result->expiresAt?->getTimestamp());
    }

    public function testFetchCurrentTokenKeepsTheStoredTokensWhenTheAnswerLeavesThemOut(): void
    {
        // The keep-alive answer is not verified to repeat the tokens nor the passport id
        $this->server->answer(0, ['expireTime' => 1_801_267_200_000]);

        $result = $this->server->client()->fetchCurrentToken(self::session());

        self::assertSame('stored-channel-token', $result->channelToken);
        self::assertSame('stored-hei-token', $result->heiToken);
        self::assertSame('', $result->passportId);
        self::assertNull($result->sdkUid);
        self::assertSame(1_801_267_200, $result->expiresAt?->getTimestamp());
    }

    public function testQueryRolesSendsTheTokensInTheBodyAndParsesTheRoles(): void
    {
        $this->server->answer(0, ['list' => [
            [
                'appId' => 'silver',
                'roleUid' => '978000123456',
                'roleName' => 'Silverette',
                'serverId' => '978',
                'serverName' => 'Europe',
                'avatarKey' => '10010001',
                'extParams' => '{"level":34,"avatarKey":"10010001","storeStatus":1}',
                'headImg' => '',
            ],
            // Other Elementa games are listed too: the sync filters them
            ['appId' => 'othergame', 'roleUid' => '1001', 'roleName' => 'Other', 'serverId' => '1', 'extParams' => '{}'],
            // Not a role
            ['appId' => 'silver', 'roleName' => 'No uid'],
            'not an object',
        ]]);

        $roles = $this->server->client()->queryRoles(self::session());

        self::assertSame('https://login.elementagames.com/v3/api/v3/passport/role/query', $this->server->requests[0]['url']);
        self::assertSame([
            'roleQueryScope' => 'ALL',
            'serverType' => 'FORMAL',
            'channelToken' => 'stored-channel-token',
            'heiToken' => 'stored-hei-token',
            'udid' => self::UDID,
        ], $this->onlyPayload());

        self::assertCount(2, $roles);
        self::assertSame('silver', $roles[0]->appId);
        self::assertSame('978000123456', $roles[0]->roleUid);
        self::assertSame('Silverette', $roles[0]->roleName);
        self::assertSame('978', $roles[0]->serverId);
        self::assertSame('Europe', $roles[0]->serverName);
        self::assertSame(34, $roles[0]->level);
        self::assertSame('10010001', $roles[0]->avatarKey);
        self::assertSame('othergame', $roles[1]->appId);
        self::assertNull($roles[1]->level);
    }

    public function testQueryRolesWithoutListReturnsNoRole(): void
    {
        $this->server->answer(0, ['total' => 0]);

        self::assertSame([], $this->server->client()->queryRoles(self::session()));
    }

    public function testGeneratedUdidsAreRandomUuids(): void
    {
        $udid = ElementaSdkClient::generateUdid();

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $udid);
        self::assertNotSame($udid, ElementaSdkClient::generateUdid());
    }

    /**
     * A success whose encrypted data does not open confirms nothing: it is an outage, so that a session read never
     * records a success Elementa did not confirm (the stored tokens would otherwise stand in).
     */
    public function testAnAnswerThatCannotBeDecryptedIsAnOutage(): void
    {
        $this->server->respondWith(static fn (string $key): MockResponse => new MockResponse(json_encode([
            'code' => 0,
            'data' => ElementaEnvelopeCipher::encrypt(json_encode(FakeElementaServer::sessionData()), random_bytes(32)),
        ])));

        $this->expectException(ElementagamesUnavailableException::class);
        $this->server->client()->fetchCurrentToken(self::session());
    }
}
