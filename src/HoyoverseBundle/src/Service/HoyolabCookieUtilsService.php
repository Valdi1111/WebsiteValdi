<?php

namespace App\HoyoverseBundle\Service;

use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Exception\ConfigurationException;
use App\HoyoverseBundle\Exception\HoyolabException;
use App\HoyoverseBundle\Exception\HoyolabUnavailableException;
use App\HoyoverseBundle\Model\ParsedCookie;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Service providing utility functions for parsing, filtering, and
 * refreshing HoYoLAB/HoYoverse authentication cookies and tokens.
 */
class HoyolabCookieUtilsService
{
    /**
     * Endpoint used to obtain new ltoken and cookie_token credentials via stoken.
     */
    private const string REFRESH_API = 'https://sg-public-api.hoyoverse.com/account/ma-passport/token/getBySToken';

    /**
     * Endpoint used to obtain gacha authkey via stoken.
     */
    private const string GEN_AUTHKEY_API = 'https://api-os-takumi.hoyoverse.com/binding/api/genAuthKey';

    /**
     * HoYoLAB Application identifier required by the passport API.
     */
    public const string APP_ID = 'c9oqaq3s3gu8';

    /**
     * Static cryptographic salt used to generate the v1 Dynamic Secret (DS) header.
     */
    public const string APP_LOGIN_SALT = 'IZPgfb0dRPtBeLuFkdDznSZ6f4wWt6y2';

    /** These requests do not go through hoyoverse.hoyolab.client: the same timeout, instead of 60 seconds */
    private const int TIMEOUT_SECONDS = 10;

    private const int LOGIN_REQUIRED_RETCODE = -100;

    public function __construct(
        private readonly HttpClientInterface   $httpClient,
        #[Target('hoyoverse')]
        private readonly LoggerInterface       $logger,
        private readonly DenormalizerInterface $denormalizer,
        private readonly HoyolabUtilsService   $hoyolabUtils,
    ) {
    }

    /**
     * Retrieves the configured logger instance.
     */
    public function getLogger(): LoggerInterface
    {
        return $this->logger;
    }

    /**
     * Parses a raw delimited cookie string into a validated ParsedCookie instance.
     *
     * @param string $cookieString The raw cookie string (e.g., "key=value; other=value").
     *
     * @return ParsedCookie The populated model containing authentication tokens and identifiers.
     *
     * @throws ConfigurationException If required tokens (ltoken_v2, ltuid_v2, ltmid_v2) are missing. The message names
     *                                only the missing tokens, never the cookie.
     */
    public function parseCookie(#[\SensitiveParameter] string $cookieString): ParsedCookie
    {
        $cookieMap = $this->toMap($cookieString);

        $cookie = $this->denormalizer->denormalize($cookieMap, ParsedCookie::class);
        if (!$cookie->isValid()) {
            // Token names only: the cookie holds the account credentials, and this message reaches logs and failed messages
            $missing = array_keys(array_filter([
                'ltoken_v2' => $cookie->getLtokenV2(),
                'ltuid_v2'  => $cookie->getLtuidV2(),
                'ltmid_v2'  => $cookie->getLtmidV2(),
            ], static fn (?string $value): bool => empty($value)));

            throw new ConfigurationException(sprintf('The cookie lacks %s.', implode(', ', $missing)));
        }

        return $cookie;
    }

    /**
     * Same as parseCookie(), but returns null instead of throwing when the cookie is missing or lacks the basic tokens.
     * Prefer it when the caller reports the problem itself, naming the account: see ConfigurationException::invalidCookie().
     */
    public function tryParseCookie(#[\SensitiveParameter] ?string $cookieString): ?ParsedCookie
    {
        if ($cookieString === null || trim($cookieString) === '') {
            return null;
        }

        try {
            return $this->parseCookie($cookieString);
        } catch (ConfigurationException) {
            return null;
        }
    }

    /**
     * Whether the cookie carries the tokens required by the HoYoLAB web code redemption endpoints
     * (cookie_token_v2, account_mid_v2, account_id_v2). They are the same for every auto-redeemable game.
     */
    public function canRedeemCodes(#[\SensitiveParameter] ?string $cookieString): bool
    {
        return $this->tryParseCookie($cookieString)?->canRedeemCodes() ?? false;
    }

    /**
     * Whether the cookie carries stoken_v2, which renews the other tokens and gives the authkey of the pulls.
     */
    public function canAutoRenew(#[\SensitiveParameter] ?string $cookieString): bool
    {
        return $this->tryParseCookie($cookieString)?->canAutoRenew() ?? false;
    }

    /**
     * Filters a delimited cookie string using optional key whitelists or blacklists.
     *
     * @param string        $cookieString The raw cookie string to filter.
     * @param string        $separator    The cookie delimiter (defaults to ';').
     * @param array<string> $whitelist    If provided, only keys matching this list are retained.
     * @param array<string> $blacklist    If provided (and whitelist is empty), keys matching this list are excluded.
     *
     * @return string The reconstructed cookie string.
     */
    public function filterCookie(#[\SensitiveParameter] string $cookieString, string $separator = ';', array $whitelist = [], array $blacklist = []): string
    {
        if (!empty($whitelist)) {
            $filtered = array_filter(
                $this->toMap($cookieString, $separator),
                static fn(string $key): bool => in_array($key, $whitelist, true),
                ARRAY_FILTER_USE_KEY
            );
            return http_build_query($filtered, '', "$separator ");
        }

        if (!empty($blacklist)) {
            $filtered = array_filter(
                $this->toMap($cookieString, $separator),
                static fn(string $key): bool => !in_array($key, $blacklist, true),
                ARRAY_FILTER_USE_KEY
            );
            return http_build_query($filtered, '', "$separator ");
        }

        return $cookieString;
    }

    /**
     * Converts a delimited cookie string into an associative array of key => value pairs.
     *
     * @param string $cookieString The delimited string to parse.
     * @param string $separator    The delimiter character (defaults to ';').
     *
     * @return array<string, string> Key-value map of parsed cookie properties.
     */
    public function toMap(#[\SensitiveParameter] string $cookieString, string $separator = ';'): array
    {
        $map = [];
        $parts = explode($separator, $cookieString);

        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '' || !str_contains($part, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $part, 2);
            $map[trim($key)] = trim($value);
        }

        return $map;
    }

    /**
     * Extracts the HoYoverse account UID (ltuid_v2 / account_id_v2 / ltuid / account_id) from a raw cookie string.
     */
    public function extractAccountUid(#[\SensitiveParameter] string $cookieString): ?string
    {
        $map = $this->toMap($cookieString);
        $uid = $map['ltuid_v2'] ?? $map['account_id_v2'] ?? $map['ltuid'] ?? $map['account_id'] ?? null;

        return ($uid !== null && trim((string) $uid) !== '') ? trim((string) $uid) : null;
    }

    /**
     * Attempts to refresh authentication tokens by sending a request to the HoYoverse Passport API.
     * Updates the passed ParsedCookie instance in-place with fresh ltoken_v2 and cookie_token_v2 values.
     *
     * @param ParsedCookie $cookie The cookie model containing the refresh stoken_v2 and account IDs.
     *
     * @return bool True if tokens were successfully refreshed, false if HoYoverse asks for a new login (or stoken_v2 is
     *              missing).
     *
     * @throws HoyolabUnavailableException When HoYoverse could not be reached (network, timeout, HTTP 5xx/429,
     *                                     unreadable body) or gave any other answer ("System busy"): it says nothing
     *                                     about the cookie.
     */
    public function renew(ParsedCookie $cookie): bool
    {
        if (!$cookie->canAutoRenew()) {
            $this->getLogger()->warning('HoYoAuth: Refresh skipped, stoken missing for ltuid: ' . ($cookie->getLtuidV2() ?? 'unknown'));
            return false;
        }

        $cookieHeader = $this->buildCookieHeader($cookie);

        try {
            $response = $this->httpClient->request(Request::METHOD_POST, self::REFRESH_API, [
                'headers' => [
                    'ds'           => $this->generateDynamicSecret(),
                    'x-rpc-app_id' => self::APP_ID,
                    'Cookie'       => $cookieHeader,
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'dst_token_types' => [2, 4], // 2 = ltoken_v2, 4 = cookie_token_v2
                ],
                'timeout' => self::TIMEOUT_SECONDS,
            ]);

            $statusCode = $response->getStatusCode();
            if (HoyolabUnavailableException::isUnavailableStatus($statusCode)) {
                throw new HoyolabUnavailableException(sprintf('HoYoverse passport API answered HTTP %d.', $statusCode));
            }

            $payload = $response->toArray(false);
            $retcode = $payload['retcode'] ?? null;

            // The one answer that says that stoken_v2 is not valid any more
            if ($retcode === self::LOGIN_REQUIRED_RETCODE) {
                $this->getLogger()->error('HoYoAuth: the renewal was refused, a new login is needed', [
                    'retcode' => $retcode,
                    'message' => $payload['message'] ?? 'Unknown error',
                    'ltuid'   => $cookie->getLtuidV2(),
                ]);
                return false;
            }

            $tokens = [];
            foreach ($payload['data']['tokens'] ?? [] as $item) {
                if (($item['token_type'] ?? null) === 2) {
                    $tokens['ltoken_v2'] = $item['token'];
                } elseif (($item['token_type'] ?? null) === 4) {
                    $tokens['cookie_token_v2'] = $item['token'];
                }
            }

            if ($statusCode !== Response::HTTP_OK || $retcode !== 0 || empty($tokens['ltoken_v2']) || empty($tokens['cookie_token_v2'])) {
                // The names of the tokens received, never the answer: it holds the ones that work
                throw new HoyolabUnavailableException(sprintf(
                    'HoYoverse passport API answered HTTP %d, retcode %s, tokens: %s.',
                    $statusCode,
                    json_encode($retcode),
                    implode(', ', array_keys($tokens)) ?: 'none'
                ));
            }

            // Persist newly acquired tokens into the model instance
            $cookie->setLtokenV2($tokens['ltoken_v2']);
            $cookie->setCookieTokenV2($tokens['cookie_token_v2']);

            // Align secondary ID aliases
            $accountId  = $cookie->getAccountIdV2() ?? $cookie->getLtuidV2();
            $accountMid = $cookie->getAccountMidV2() ?? $cookie->getLtmidV2();

            $cookie->setAccountIdV2($accountId);
            $cookie->setAccountMidV2($accountMid);

            return true;
        } catch (HoyolabUnavailableException $e) {
            throw $e;
        } catch (TransportExceptionInterface|DecodingExceptionInterface) {
            // No connection, DNS or timeout, or a body that is not JSON (e.g. a captive portal page)
            throw new HoyolabUnavailableException('HoYoverse passport API could not be reached.');
        } catch (\Throwable $e) {
            $this->getLogger()->error('HoYoAuth: Exception thrown during refresh request: ' . $e->getMessage(), [
                'exception' => $e,
                'ltuid'     => $cookie->getLtuidV2(),
            ]);
            throw new HoyolabUnavailableException('The answer of the HoYoverse passport API could not be used.');
        }
    }

    /**
     * Builds the complete set of required cookies and backward-compatibility aliases
     * to prevent -100 "login status invalid" authentication errors.
     *
     * @param ParsedCookie $cookie The cookie model containing target account credentials.
     *
     * @return string Semicolon-separated Cookie header string.
     */
    private function buildCookieHeader(ParsedCookie $cookie): string
    {
        $parts = [];

        $stoken = $cookie->getStokenV2();
        $parts[] = "stoken={$stoken}";
        $parts[] = "stoken_v2={$stoken}";

        $uid = $cookie->getAccountIdV2() ?? $cookie->getLtuidV2();
        if ($uid !== null && $uid !== '') {
            $parts[] = "account_id={$uid}";
            $parts[] = "account_id_v2={$uid}";
            $parts[] = "ltuid={$uid}";
            $parts[] = "ltuid_v2={$uid}";
        }

        $mid = $cookie->getAccountMidV2() ?? $cookie->getLtmidV2();
        if ($mid !== null && $mid !== '') {
            $parts[] = "mid={$mid}";
            $parts[] = "account_mid_v2={$mid}";
            $parts[] = "ltmid_v2={$mid}";
        }

        return implode('; ', $parts);
    }

    /**
     * Generates a v1 Dynamic Secret (DS) header string: {timestamp},{random},{hash}.
     * Required by HoYoverse API security checks.
     *
     * @return string Formatted DS header value.
     */
    private function generateDynamicSecret(): string
    {
        $timestamp = time();
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $maxIndex = strlen($alphabet) - 1;

        $random = '';
        for ($i = 0; $i < 6; $i++) {
            $random .= $alphabet[random_int(0, $maxIndex)];
        }

        $hash = md5(sprintf('salt=%s&t=%d&r=%s', self::APP_LOGIN_SALT, $timestamp, $random));

        return sprintf('%d,%s,%s', $timestamp, $random, $hash);
    }

    /**
     * Generates a temporary gacha authkey for the given game profile using stoken_v2.
     *
     * @throws ConfigurationException
     * @throws HoyolabException
     */
    public function generateAuthKey(
        HoyoverseGameProfile $profile,
        string $authAppId = 'webview_gacha'
    ): string {
        $account = $profile->getAccount();
        if ($account === null) {
            throw new ConfigurationException('GameProfile does not have an associated HoyoverseAccount.');
        }

        // The message reaches the pull sync tracker, which the user sees: name the account, not the cookie
        $parsedCookie = $this->tryParseCookie($account->getCookie())
            ?? throw ConfigurationException::invalidCookie($account->getId());
        $stoken = $parsedCookie->getStokenV2();

        if (empty($stoken)) {
            throw new ConfigurationException(sprintf(
                'HoyoverseAccount ID %d is missing an stoken. Cannot generate gacha authkey.',
                $account->getId()
            ));
        }

        $body = [
            'auth_appid' => $authAppId,
            'game_biz' => $profile->getGameBiz(),
            'game_uid' => (int) $profile->getGameUid(),
            'region' => $profile->getRegion(),
        ];

        $ds = $this->hoyolabUtils->generateDsV2([], $body);
        $cookieHeader = $this->buildCookieHeader($parsedCookie);

        try {
            $response = $this->httpClient->request(Request::METHOD_POST, self::GEN_AUTHKEY_API, [
                'headers' => [
                    'Cookie' => $cookieHeader,
                    'DS' => $ds,
                    'x-rpc-app_version' => '2.40.1',
                    'x-rpc-client_type' => '5',
                    'Content-Type' => 'application/json',
                ],
                'json' => $body,
                'timeout' => self::TIMEOUT_SECONDS,
            ]);

            $data = $response->toArray(false);
        } catch (\Throwable $e) {
            throw new HoyolabException('HTTP request failed while generating authkey: ' . $e->getMessage(), 0, $e);
        }

        if (($data['retcode'] ?? -1) !== 0) {
            throw new HoyolabException(sprintf(
                'Failed to generate authkey for profile %s: %s (retcode: %d)',
                $profile->getNickname(),
                $data['message'] ?? 'Unknown error',
                $data['retcode'] ?? -1
            ))->setHoyolabRetcode($data['retcode'] ?? null);
        }

        if (empty($data['data']['authkey'])) {
            throw new HoyolabException('Authkey response did not contain an authkey.');
        }

        return (string) $data['data']['authkey'];
    }
}
