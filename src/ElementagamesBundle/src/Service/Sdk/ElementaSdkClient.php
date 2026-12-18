<?php

namespace App\ElementagamesBundle\Service\Sdk;

use App\ElementagamesBundle\Exception\ElementagamesApiException;
use App\ElementagamesBundle\Exception\ElementagamesAuthException;
use App\ElementagamesBundle\Exception\ElementagamesCaptchaRequiredException;
use App\ElementagamesBundle\Exception\ElementagamesUnavailableException;
use App\ElementagamesBundle\Model\Sdk\ElementaLoginResult;
use App\ElementagamesBundle\Model\Sdk\ElementaRole;
use App\ElementagamesBundle\Model\Sdk\ElementaSession;
use Symfony\Component\DependencyInjection\Attribute\AutowireInline;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client of the Elementa passport login API (https://login.elementagames.com/v3), the one used by the Silver Palace
 * code redemption page and the Elementa User Center.
 *
 * Every call is a POST whose JSON body is sealed by {@see ElementaEnvelopeCipher}; the `data` / `ret` field of the
 * answer is decrypted with the same key. Bodies carry the password and the tokens, so the HTTP client is built inline
 * without logger nor profiler tracing, there is no automatic retry, and errors are rethrown without the original
 * exception.
 */
class ElementaSdkClient
{
    public const string PLATFORM = 'jssdk_passport_silverwebglobal';
    public const string APP_ID = 'silver';
    public const string SERVER_NODE = 'SG';

    /** Device label of our sessions, shown in the "trusted devices" list of the Elementa User Center. */
    public const string DEVICE_MODEL = 'WebsiteValdi';
    public const string DEVICE_BRAND = 'Silver Palace Integration';

    /** Captcha kind of the global site: Tencent Captcha (international). */
    public const string VERIFIER_TENCENT = 'tianyuIntl';
    public const string TENCENT_CAPTCHA_APP_ID = '189907502';

    public const int CODE_OK = 0;
    public const int CODE_ACCOUNT_NOT_FOUND = 40;
    public const int CODE_WRONG_PASSWORD = 45;

    /**
     * Codes meaning the stored session is no longer valid (heiToken / channelToken refused, login expired).
     * 28 (VALIDATE_TOKEN_ERROR) is what an older channelToken gets once a new login replaced it.
     */
    public const array INVALID_SESSION_CODES = [5, 28, 90, 91, 1028, 1033];

    /** Risk control refusals of a login. */
    public const array RISK_CODES = [1015, 1062, 1063];

    private const string ORIGIN = 'https://usercenter.elementagames.com';

    private readonly string $sessionId;

    public function __construct(
        #[AutowireInline([HttpClient::class, 'create'], [[
            'base_uri' => 'https://login.elementagames.com',
            'timeout' => 20,
            'headers' => [
                'Accept' => '*/*',
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36',
                'Origin' => self::ORIGIN,
                'Referer' => self::ORIGIN . '/',
            ],
        ]])]
        private readonly HttpClientInterface $client,
        private readonly ElementaEnvelopeCipher $cipher,
    ) {
        $this->sessionId = Uuid::v4()->toRfc4122();
    }

    /**
     * New device id for an account: generated once and stored, every later call of the account reuses it.
     */
    public static function generateUdid(): string
    {
        return Uuid::v4()->toRfc4122();
    }

    /**
     * Email + password login. Without a captcha result the server may answer 1030 (captcha required); the same
     * payload is then sent again with the solved captcha.
     *
     * @param array{ticket: string, randstr: string}|null $captcha solved Tencent captcha
     *
     * @throws ElementagamesCaptchaRequiredException when the server wants a (new) captcha
     */
    public function webLogin(string $email, #[\SensitiveParameter] string $password, string $udid, ?array $captcha = null): ElementaLoginResult
    {
        $payload = [
            'platform' => self::PLATFORM,
            'channelAppId' => '',
            'channelUid' => '',
            'channelToken' => '',
            'subChannelName' => 'onekey',
            'appId' => self::APP_ID,
            'serverNode' => self::SERVER_NODE,
            'deviceModel' => self::DEVICE_MODEL,
            'deviceBrand' => self::DEVICE_BRAND,
            'channelName' => 'email',
            'extraParams' => json_encode([
                'account' => mb_strtolower(trim($email)),
                'password' => $password,
                'sub_channel' => 'web2',
                'jssdkPlatform' => self::PLATFORM,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'udid' => $udid,
        ];
        if ($captcha !== null) {
            $payload['verifierType'] = self::VERIFIER_TENCENT;
            $payload['captchaToken'] = ['ticket' => $captcha['ticket'], 'randStr' => $captcha['randstr']];
        }

        $data = $this->call('/api/v3/webLogin', $payload, $udid, ['Lys-PageSource' => 'login_email_password'], login: true);

        return ElementaLoginResult::fromAnswer($data)
            ?? throw new ElementagamesApiException('Elementa Games did not return a session.');
    }

    /**
     * Reads the current session: it confirms the tokens are valid and pushes their expiry 30 days ahead.
     * Each call adds a row to the account's login history, so it is meant for the weekly keep-alive only.
     *
     * @throws ElementagamesAuthException when the session is no longer valid
     */
    public function fetchCurrentToken(ElementaSession $session): ElementaLoginResult
    {
        $data = $this->call('/api/v3/fetchCurrentToken', [
            'appId' => self::APP_ID,
            'channelToken' => $session->channelToken,
            'heiToken' => $session->heiToken,
            'udid' => $session->udid,
        ], $session->udid);

        // The answer of a session read may leave out the passport id or the tokens: the current ones still apply
        return ElementaLoginResult::fromAnswer($data, $session)
            ?? throw new ElementagamesApiException('Elementa Games did not return the session.');
    }

    /**
     * Game roles of the account (every Elementa game; filter on {@see ElementaRole::$appId}).
     * The tokens go in the body: no cookie is needed and nothing is added to the login history.
     *
     * @return list<ElementaRole>
     *
     * @throws ElementagamesAuthException when the session is no longer valid
     */
    public function queryRoles(ElementaSession $session): array
    {
        $data = $this->call('/api/v3/passport/role/query', [
            'roleQueryScope' => 'ALL',
            'serverType' => 'FORMAL',
            'channelToken' => $session->channelToken,
            'heiToken' => $session->heiToken,
            'udid' => $session->udid,
        ], $session->udid);

        $roles = [];
        foreach ((array) ($data['list'] ?? []) as $entry) {
            $role = is_array($entry) ? ElementaRole::fromAnswer($entry) : null;
            if ($role !== null) {
                $roles[] = $role;
            }
        }

        return $roles;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     *
     * @return array<string, mixed> the decrypted answer payload ([] when the answer has none)
     */
    private function call(string $endpoint, array $payload, string $udid, array $headers = [], bool $login = false): array
    {
        $sealed = $this->cipher->seal($payload);

        try {
            $response = $this->client->request('POST', '/v3' . $endpoint, [
                'body' => $sealed->body,
                'headers' => $headers + [
                    'Content-Type' => 'application/json; charset=UTF-8',
                    'Lys-Service' => 'web',
                    'lys-request-base64encoded' => 'true',
                    'Lys-Client-Pub' => $sealed->clientPublicKey,
                    'Lys-TraceId' => bin2hex(random_bytes(16)),
                    'Lys-SessionId' => $this->sessionId,
                    'Lys-DcAppId' => 'sdk_jssdken_prod',
                    'Lys-JshostType' => 'silver_obtshare',
                    'sdk-udid' => $udid,
                ],
            ]);
            $statusCode = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (HttpClientExceptionInterface) {
            throw new ElementagamesUnavailableException();
        }

        if ($statusCode >= 500 || $statusCode === 429) {
            throw new ElementagamesUnavailableException();
        }

        try {
            $answer = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ElementagamesUnavailableException();
        }
        if (!is_array($answer)) {
            throw new ElementagamesUnavailableException();
        }

        $code = isset($answer['code']) && is_numeric($answer['code']) ? (int) $answer['code'] : null;
        $data = $this->openPayload($answer, $sealed->key);
        if ($data === null) {
            // A success whose payload cannot be read confirms nothing: treat it as an outage, never as a success
            if ($code === self::CODE_OK) {
                throw new ElementagamesUnavailableException();
            }
            $data = [];
        }

        if ($statusCode >= 400 && $code === null) {
            throw new ElementagamesApiException(sprintf('Elementa Games request failed (HTTP %d).', $statusCode), null, 502);
        }

        return match (true) {
            $code === self::CODE_OK => $data,
            $code === ElementagamesCaptchaRequiredException::CODE => throw new ElementagamesCaptchaRequiredException(
                is_string($data['verifierType'] ?? null) ? $data['verifierType'] : null,
            ),
            // A login has no session yet: these codes then fall through to the generic error below
            !$login && in_array($code, self::INVALID_SESSION_CODES, true) => throw new ElementagamesAuthException(apiCode: $code),
            $login && $code === self::CODE_ACCOUNT_NOT_FOUND => throw new ElementagamesApiException('No Elementa Games account uses this email address.', $code),
            $login && $code === self::CODE_WRONG_PASSWORD => throw new ElementagamesApiException('Wrong email address or password.', $code),
            in_array($code, self::RISK_CODES, true) => throw new ElementagamesApiException(
                'Elementa Games refused the request for security reasons. Sign in once on the official website, then try again later.',
                $code,
            ),
            default => throw new ElementagamesApiException(sprintf('Elementa Games request failed (code %s).', $code ?? 'unknown'), $code),
        };
    }

    /**
     * The decrypted `data` or `ret` field of an answer (plain JSON fields are kept as they are).
     *
     * @param array<string, mixed> $answer
     *
     * @return array<string, mixed>|null [] when the answer has no payload, null when it has one that cannot be read
     *                                   (neither decryptable nor JSON)
     */
    private function openPayload(array $answer, #[\SensitiveParameter] string $key): ?array
    {
        $unreadable = false;
        foreach (['data', 'ret'] as $field) {
            $value = $answer[$field] ?? null;
            if (is_array($value)) {
                return $value;
            }
            if (!is_string($value) || $value === '') {
                continue;
            }

            try {
                $value = $this->cipher->open($value, $key);
            } catch (\RuntimeException) {
                // Not encrypted: some answers carry plain text
            }

            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $decoded;
            }
            $unreadable = true;
        }

        return $unreadable ? null : [];
    }
}
