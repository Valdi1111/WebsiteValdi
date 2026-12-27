<?php

namespace App\KurogamesBundle\Service\Sdk;

use App\GamesBundle\Service\Status\LiveReadDeadline;
use App\KurogamesBundle\Exception\KurogamesAuthException;
use App\KurogamesBundle\Exception\KurogamesCaptchaRequiredException;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Exception\KurogamesRecordExpiredException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Model\ConveneUrl;
use App\KurogamesBundle\Model\Sdk\PlayerInfo;
use App\KurogamesBundle\Model\Sdk\SdkAutoLoginResult;
use App\KurogamesBundle\Model\Sdk\SdkLoginResult;
use App\KurogamesBundle\Model\Sdk\SdkToken;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireInline;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client of the Kuro Games global SDK (the one of the PC launcher), of the launcher API and of the convene record
 * API of Wuthering Waves. Undocumented: constants and signature come from the game's SDK configuration and may
 * break with any SDK update (SDK_VERSION).
 *
 * Passwords, tokens and record ids travel in the request bodies, so:
 * - the HTTP client is built inline, without logger nor profiler tracing, and without automatic retry (a retried
 *   "auto.lg" would rotate the auto token twice);
 * - errors never chain the transport exception nor quote the API message: only the numeric status is logged.
 *
 * Chain of a session: emailLogin() or autoLogin() -> getToken() -> generateOauthCode() -> queryPlayerInfo() /
 * queryRole(). The same oauth code serves several launcher calls.
 */
class KurogamesSdkClient
{
    public const string SDK_BASE_URL = 'https://sdkapi.kurogame-service.com/sdkcom/v2';
    public const string LAUNCHER_BASE_URL = 'https://pc-launcher-sdk-api.kurogame.net/game';
    public const string CONVENE_RECORDS_URL = 'https://gmserver-api.aki-game2.net/gacha/record/query';

    public const string CLIENT_ID = '7rxmydkibzzsf12om5asjnoo';
    public const string PRODUCT_KEY = '5c063821193f41e09f1c4fdd7567dda3';
    /** Also sent as "client_secret", and appended to the signed string */
    public const string APP_KEY = '32gh5r0p35ullmxrzzwk40ly';
    public const string PROJECT_ID = 'G153';
    /** Product of the login calls (emailPwd.lg, auto.lg) */
    public const string PRODUCT_LOGIN = 'A1730';
    /** Product of the token calls (getToken.lg, tokenCheck.lg, oauth/code/generate.lg) */
    public const string PRODUCT_TOKEN = 'A1725';
    public const string SDK_VERSION = '2.6.1';
    public const string CHANNEL_EMAIL_LOGIN = '240';
    public const string CHANNEL_AUTO_LOGIN = '171';
    public const string OAUTH_SCOPE = 'launcher';
    public const string CONVENE_LANGUAGE = 'en';

    /** Launcher "code": the data is being prepared, ask again shortly */
    public const int LAUNCHER_CODE_RETRY = 1005;
    public const int LAUNCHER_MAX_ATTEMPTS = 5;
    private const float LAUNCHER_RETRY_DELAY = 0.5;
    private const float LAUNCHER_RETRY_MULTIPLIER = 1.6;
    private const float LAUNCHER_RETRY_MAX_DELAY = 2.0;

    /** Marker of a maintenance message, whatever the code */
    private const string MAINTENANCE_MARKER = '维护';

    /** Position pairs swapped in the hexadecimal MD5 of a signature */
    private const array SIGN_SWAPS = [[1, 13], [5, 17], [7, 23]];

    /** GeeTest v4 validate key => SDK form field */
    private const array CAPTCHA_FIELDS = [
        'captcha_output' => 'geetestCaptchaOutput',
        'gen_time' => 'geetestGenTime',
        'lot_number' => 'geetestLotNumber',
        'pass_token' => 'geetestPassToken',
    ];

    public function __construct(
        #[AutowireInline([HttpClient::class, 'create'], [[
            'timeout' => 20,
            'max_redirects' => 0,
            'headers' => [
                'User-Agent' => 'Mozilla/5.0',
            ],
        ]])]
        private readonly HttpClientInterface $client,
        #[Target('kurogames')]
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
        private readonly ?LiveReadDeadline $deadline = null,
    ) {
    }

    /**
     * Random device id sent as "deviceNum" with every call of an account (uppercase UUID v4, fixed per account).
     */
    public static function generateDeviceNum(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return strtoupper(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4)));
    }

    /**
     * Signature of an SDK form: MD5 of the "key=value&" pairs sorted by key (without "sign", "market" and null
     * values) followed by the app key, with three pairs of hexadecimal characters swapped.
     *
     * @param array<string, scalar|null> $payload
     */
    public static function sign(array $payload): string
    {
        unset($payload['sign'], $payload['market']);
        ksort($payload, \SORT_STRING);

        $pairs = '';
        foreach ($payload as $key => $value) {
            if (null !== $value) {
                $pairs .= $key.'='.$value.'&';
            }
        }

        $digest = md5($pairs.self::APP_KEY);
        foreach (self::SIGN_SWAPS as [$i, $j]) {
            [$digest[$i], $digest[$j]] = [$digest[$j], $digest[$i]];
        }

        return $digest;
    }

    /**
     * Password obfuscation of the SDK: base64, then characters two positions apart swapped in two passes.
     */
    public static function scramble(#[\SensitiveParameter] string $password): string
    {
        $chars = base64_encode($password);
        $length = \strlen($chars);

        foreach ([0, 1] as $offset) {
            for ($i = $offset; $i + 2 < $length; $i += 4) {
                [$chars[$i], $chars[$i + 2]] = [$chars[$i + 2], $chars[$i]];
                if ($i + 6 >= $length) {
                    break;
                }
            }
        }

        return $chars;
    }

    /**
     * Email + password login.
     *
     * @param array{captcha_output: string, gen_time: string, lot_number: string, pass_token: string}|null $captcha
     *                                                                                                              GeeTest v4 validate result, sent when a previous attempt asked for a captcha
     *
     * @throws KurogamesCaptchaRequiredException when the SDK asks for a captcha (solve CAPTCHA_ID, then call again with $captcha)
     * @throws KurogamesException                when the login is refused (wrong credentials...): see getApiCode()
     * @throws KurogamesUnavailableException
     */
    public function emailLogin(string $email, #[\SensitiveParameter] string $password, string $deviceNum, #[\SensitiveParameter] ?array $captcha = null): SdkLoginResult
    {
        $form = [
            '__e__' => 1,
            'email' => $email,
            'password' => self::scramble($password),
            'deviceNum' => $deviceNum,
            'client_id' => self::CLIENT_ID,
            'platform' => 'PC',
            'productId' => self::PRODUCT_LOGIN,
            'productKey' => self::PRODUCT_KEY,
            'projectId' => self::PROJECT_ID,
            'redirect_uri' => 1,
            'response_type' => 'code',
            'sdkVersion' => self::SDK_VERSION,
            'channelId' => self::CHANNEL_EMAIL_LOGIN,
        ];
        $form['sign'] = self::sign($form);

        // The captcha fields are added after the signature and are not part of it
        foreach (self::CAPTCHA_FIELDS as $key => $field) {
            if (null !== $captcha) {
                $form[$field] = (string) ($captcha[$key] ?? '');
            }
        }

        return $this->createLoginResult($this->sdkRequest('login/emailPwd.lg', $form), 'login/emailPwd.lg');
    }

    /**
     * Login with the auto token, without password. The returned auto token replaces the one sent, which Kuro
     * invalidates at once: store it before anything else. That is why only the auto token is required in the
     * answer: without "code" the caller still has to save the rotation.
     *
     * @throws KurogamesAuthException        when the auto token is refused (the account must log in again)
     * @throws KurogamesUnavailableException
     */
    public function autoLogin(#[\SensitiveParameter] string $autoToken, string $deviceNum): SdkAutoLoginResult
    {
        $form = [
            'token' => $autoToken,
            'client_id' => self::CLIENT_ID,
            'deviceNum' => $deviceNum,
            'sdkVersion' => self::SDK_VERSION,
            'productId' => self::PRODUCT_LOGIN,
            'projectId' => self::PROJECT_ID,
            'redirect_uri' => 1,
            'response_type' => 'code',
            'channelId' => self::CHANNEL_AUTO_LOGIN,
        ];
        $form['sign'] = self::sign($form);

        $data = $this->sdkRequest('login/auto.lg', $form);
        $newAutoToken = self::stringOrNull($data['autoToken'] ?? $data['auto_token'] ?? null);
        $code = self::stringOrNull($data['code'] ?? null);
        $cuid = self::stringOrNull($data['cuid'] ?? $data['id'] ?? null);
        if (null === $newAutoToken || null === $code) {
            $this->logger->warning('Kuro login response is incomplete.', [
                'endpoint' => 'login/auto.lg',
                'has_code' => null !== $code,
                'has_auto_token' => null !== $newAutoToken,
                'has_cuid' => null !== $cuid,
            ]);
        }
        if (null === $newAutoToken) {
            throw new KurogamesException('Kuro Games did not return a login session.');
        }

        return new SdkAutoLoginResult($newAutoToken, $code, $cuid);
    }

    /**
     * Exchanges the one-time code of a login for an access token.
     *
     * @throws KurogamesAuthException
     * @throws KurogamesUnavailableException
     */
    public function getToken(#[\SensitiveParameter] string $code, string $deviceNum): SdkToken
    {
        $form = [
            'client_id' => self::CLIENT_ID,
            'client_secret' => self::APP_KEY,
            'code' => $code,
            'deviceNum' => $deviceNum,
            'grant_type' => 'authorization_code',
            'productId' => self::PRODUCT_TOKEN,
            'projectId' => self::PROJECT_ID,
            'redirect_uri' => 1,
        ];
        $form['sign'] = self::sign($form);

        $data = $this->sdkRequest('auth/getToken.lg', $form);
        $accessToken = self::stringOrNull($data['access_token'] ?? null);
        if (null === $accessToken) {
            throw new KurogamesException('Kuro Games did not return an access token.');
        }

        return new SdkToken($accessToken, max(0, (int) ($data['expires_in'] ?? 0)));
    }

    /**
     * One-time code of the launcher API, from a valid access token. This call is not signed.
     *
     * @throws KurogamesAuthException        when the access token is refused
     * @throws KurogamesUnavailableException
     */
    public function generateOauthCode(#[\SensitiveParameter] string $accessToken, string $deviceNum): string
    {
        $data = $this->sdkRequest('user/oauth/code/generate.lg', [
            'access_token' => $accessToken,
            'client_id' => self::CLIENT_ID,
            'client_secret' => self::APP_KEY,
            'deviceNum' => $deviceNum,
            'productId' => self::PRODUCT_TOKEN,
            'projectId' => self::PROJECT_ID,
            'redirect_uri' => 1,
            'scope' => self::OAUTH_SCOPE,
        ], $this->getLiveReadOptions());

        $oauthCode = self::stringOrNull($data['oauthCode'] ?? null);
        if (null === $oauthCode) {
            throw new KurogamesException('Kuro Games did not return an authorization code.');
        }

        return $oauthCode;
    }

    /**
     * Game roles of the account, one per server region (regions without a role are left out).
     *
     * @return list<PlayerInfo>
     *
     * @throws KurogamesUnavailableException
     */
    public function queryPlayerInfo(#[\SensitiveParameter] string $oauthCode): array
    {
        $players = [];
        foreach ($this->launcherRequest('queryPlayerInfo', ['oauthCode' => $oauthCode]) as $region => $payload) {
            $payload = self::decodeRegionPayload($payload);
            $roleId = self::stringOrNull($payload['roleId'] ?? null);
            if (null === $roleId) {
                continue;
            }

            $players[] = new PlayerInfo(
                (string) $region,
                $roleId,
                self::stringOrNull($payload['roleName'] ?? null),
                is_numeric($payload['level'] ?? null) ? (int) $payload['level'] : null,
                self::stringOrNull($payload['headPhoto'] ?? null),
            );
        }

        return $players;
    }

    /**
     * Live data of a game role ("Base", "BattlePass"...): a snapshot saved by the game server, which can lag
     * behind while the player is in game.
     *
     * @return array<string, mixed>
     *
     * @throws KurogamesException            when the response has no data for the region
     * @throws KurogamesUnavailableException
     */
    public function queryRole(#[\SensitiveParameter] string $oauthCode, int|string $playerId, string $region): array
    {
        $data = $this->launcherRequest('queryRole', [
            'oauthCode' => $oauthCode,
            'playerId' => (int) $playerId,
            'region' => $region,
        ]);

        $payload = self::decodeRegionPayload($data[$region] ?? null);
        if ([] === $payload) {
            throw new KurogamesException('Kuro Games returned no data for this game profile.');
        }

        return $payload;
    }

    /**
     * Convene history of one banner type (1-13), newest first. The API has no pagination: one call returns the
     * whole history of the type (last 6 months). Needs no login: the record id of the URL is the credential.
     *
     * Each record has resourceId, qualityLevel (3, 4, 5), resourceType, name, count and time ("Y-m-d H:i:s",
     * server time); its "cardPoolType" is a localized text, sometimes wrong: rely on the requested type.
     *
     * @return list<array<string, mixed>>
     *
     * @throws KurogamesRecordExpiredException when the record id has expired (code -1)
     * @throws KurogamesUnavailableException
     */
    public function queryConveneRecords(ConveneUrl $url, int $cardPoolType): array
    {
        $response = $this->request('convene records', self::CONVENE_RECORDS_URL, ['json' => [
            'playerId' => $url->playerId,
            // With an empty cardPoolId the API returns very few records
            'cardPoolId' => $url->resourcesId,
            'cardPoolType' => $cardPoolType,
            'serverId' => $url->serverId,
            'languageCode' => self::CONVENE_LANGUAGE,
            'recordId' => $url->recordId,
        ]]);

        $code = self::intOrNull($response['code'] ?? null);
        $this->assertNotInMaintenance('convene records', $code, $response);
        if (KurogamesRecordExpiredException::CODE_RECORD_EXPIRED === $code) {
            throw new KurogamesRecordExpiredException();
        }
        if (0 !== $code) {
            $this->logger->warning('Kuro convene record request failed.', ['code' => $code, 'card_pool_type' => $cardPoolType]);
            throw new KurogamesException('The convene history could not be read.', $code);
        }

        $records = $response['data'] ?? [];

        return \is_array($records) ? array_values(array_filter($records, \is_array(...))) : [];
    }

    /**
     * Form-encoded SDK call: the status is in "codes" (absent or 0 on success).
     *
     * @param array<string, scalar> $form
     * @param array<string, mixed>  $options
     *
     * @return array<string, mixed>
     */
    private function sdkRequest(string $endpoint, #[\SensitiveParameter] array $form, array $options = []): array
    {
        $data = $this->request($endpoint, self::SDK_BASE_URL.'/'.$endpoint, ['body' => $form] + $options);

        $code = self::intOrNull($data['codes'] ?? null);
        $this->assertNotInMaintenance($endpoint, $code, $data);
        if (null === $code || 0 === $code) {
            return $data;
        }

        // Only the numeric status is logged: the message and the rest of the body stay out of the logs
        $this->logger->warning('Kuro SDK request refused.', ['endpoint' => $endpoint, 'codes' => $code]);

        throw match ($code) {
            KurogamesCaptchaRequiredException::CODE_CAPTCHA_REQUIRED => new KurogamesCaptchaRequiredException(),
            KurogamesAuthException::CODE_INVALID_LOGIN_STATUS => new KurogamesAuthException(),
            default => new KurogamesException(sprintf('Kuro Games refused the request (code %d).', $code), $code),
        };
    }

    /**
     * JSON launcher call, asked again while the launcher answers 1005 ("retrying", data being prepared).
     *
     * @param array<string, scalar> $body
     *
     * @return array<array-key, mixed> The "data" object of the response, keyed by region
     */
    private function launcherRequest(string $endpoint, #[\SensitiveParameter] array $body): array
    {
        $delay = self::LAUNCHER_RETRY_DELAY;
        for ($attempt = 1; ; ++$attempt) {
            $response = $this->request($endpoint, self::LAUNCHER_BASE_URL.'/'.$endpoint, ['json' => $body] + $this->getLiveReadOptions());
            $code = self::intOrNull($response['code'] ?? null);
            if (self::LAUNCHER_CODE_RETRY !== $code) {
                break;
            }
            if ($attempt >= self::LAUNCHER_MAX_ATTEMPTS) {
                $this->logger->warning('Kuro launcher data still not ready.', ['endpoint' => $endpoint, 'attempts' => $attempt]);
                throw new KurogamesUnavailableException('Kuro Games data is not ready yet. Please try again later.', $code);
            }

            $this->clock->sleep($delay);
            $delay = min($delay * self::LAUNCHER_RETRY_MULTIPLIER, self::LAUNCHER_RETRY_MAX_DELAY);
        }

        $this->assertNotInMaintenance($endpoint, $code, $response);

        $data = $response['data'] ?? null;
        if (\is_string($data)) {
            $data = json_decode($data, true);
        }
        if (!\is_array($data)) {
            $this->logger->warning('Kuro launcher request failed.', ['endpoint' => $endpoint, 'code' => $code]);
            throw new KurogamesException(sprintf('Kuro Games refused the request (code %d).', $code ?? 0), $code);
        }

        return $data;
    }

    /**
     * Limit of the calls that read the live data, while a page waits for them. The calls that renew the tokens never get
     * it: Kuro replaces the auto token as soon as it is sent, so an answer that is not awaited loses the session.
     *
     * @return array{max_duration?: float}
     */
    private function getLiveReadOptions(): array
    {
        $secondsLeft = $this->deadline?->getSecondsLeft();

        return null === $secondsLeft ? [] : ['max_duration' => $secondsLeft];
    }

    /**
     * POST returning the decoded JSON object. Transport errors, HTTP 5xx/429 and unreadable bodies are outages.
     *
     * @param array<string, mixed> $options
     *
     * @return array<array-key, mixed>
     */
    private function request(string $endpoint, string $url, #[\SensitiveParameter] array $options): array
    {
        try {
            $response = $this->client->request('POST', $url, $options);
            $statusCode = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (HttpClientExceptionInterface) {
            $this->logger->warning('Kuro request failed: transport error.', ['endpoint' => $endpoint]);
            throw new KurogamesUnavailableException();
        }

        if (KurogamesUnavailableException::isUnavailableStatus($statusCode)) {
            $this->logger->warning('Kuro request failed.', ['endpoint' => $endpoint, 'http_status' => $statusCode]);
            throw new KurogamesUnavailableException();
        }

        $data = json_decode($content, true);
        if (!\is_array($data)) {
            $this->logger->warning('Kuro request failed: unreadable response.', ['endpoint' => $endpoint, 'http_status' => $statusCode]);
            throw new KurogamesUnavailableException();
        }

        return $data;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function assertNotInMaintenance(string $endpoint, ?int $code, array $data): void
    {
        $message = '';
        foreach (['msg', 'message', 'error_description'] as $key) {
            if (\is_string($data[$key] ?? null)) {
                $message .= $data[$key];
            }
        }

        if (KurogamesUnavailableException::CODE_MAINTENANCE === $code || str_contains($message, self::MAINTENANCE_MARKER)) {
            $this->logger->notice('Kuro is under maintenance.', ['endpoint' => $endpoint, 'code' => $code]);
            throw new KurogamesUnavailableException('Kuro Games is under maintenance. Please try again later.', $code);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createLoginResult(array $data, string $endpoint): SdkLoginResult
    {
        $code = self::stringOrNull($data['code'] ?? null);
        $autoToken = self::stringOrNull($data['autoToken'] ?? $data['auto_token'] ?? null);
        $cuid = self::stringOrNull($data['cuid'] ?? $data['id'] ?? null);
        if (null === $code || null === $autoToken || null === $cuid) {
            $this->logger->warning('Kuro login response is incomplete.', [
                'endpoint' => $endpoint,
                'has_code' => null !== $code,
                'has_auto_token' => null !== $autoToken,
                'has_cuid' => null !== $cuid,
            ]);
            throw new KurogamesException('Kuro Games did not return a login session.');
        }

        return new SdkLoginResult(
            $cuid,
            $code,
            $autoToken,
            self::stringOrNull($data['username'] ?? null),
            self::stringOrNull($data['email'] ?? null),
        );
    }

    /**
     * The launcher returns the data of a region either as an object or as a JSON string.
     *
     * @return array<string, mixed>
     */
    private static function decodeRegionPayload(mixed $payload): array
    {
        if (\is_string($payload)) {
            $payload = json_decode($payload, true);
        }

        return \is_array($payload) ? $payload : [];
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if (!\is_string($value) && !\is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        return '' === $value ? null : $value;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
