<?php

namespace App\ElementagamesBundle\Service\Sdk;

use App\ElementagamesBundle\Exception\ElementagamesApiException;
use App\ElementagamesBundle\Exception\ElementagamesAuthException;
use App\ElementagamesBundle\Exception\ElementagamesUnavailableException;
use App\ElementagamesBundle\Model\Gift\GiftHistoryPage;
use App\ElementagamesBundle\Model\Gift\GiftRedemption;
use App\ElementagamesBundle\Model\Gift\RedeemResult;
use App\ElementagamesBundle\Model\Sdk\ElementaSession;
use Symfony\Component\DependencyInjection\Attribute\AutowireInline;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client of the Silver Palace code redemption API (the official page silverpalace.elementagames.com/special/gift/).
 *
 * Plain JSON POSTs authenticated by the passport session in the body (channelToken, heiToken, passportId) and the role
 * (roleId = role UID, worldId = server id). The tokens travel in the bodies, so the HTTP client is built inline
 * without logger nor profiler tracing, and errors are rethrown without the original exception.
 */
class ElementaGiftClient
{
    public const int CODE_OK = 0;
    /** "Sorry, you already own this item and cannot redeem it again." */
    public const int CODE_ALREADY_REDEEMED = -19;
    /** "Verification Failed": the session was refused (e.g. replaced by a newer login from the same device). */
    public const int CODE_VERIFICATION_FAILED = -3;
    /**
     * "Sorry, you do not currently meet the requirements for this code.": the answer for an expired code, whether the
     * role redeemed it before or not (2026-12-24). The wording is wider than that, so other conditions may share it.
     */
    public const int CODE_REQUIREMENTS_NOT_MET = -15;

    private const string LANG = 'en-us';
    private const string CHANNEL_NAME = 'email';
    private const string UTM_UNKNOWN = 'unknown';

    public function __construct(
        #[AutowireInline([HttpClient::class, 'create'], [[
            'base_uri' => 'https://silverpalace.elementagames.com',
            'timeout' => 20,
            'headers' => [
                'Accept' => 'application/json',
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36',
                'Origin' => 'https://silverpalace.elementagames.com',
                'Referer' => 'https://silverpalace.elementagames.com/special/gift/',
            ],
        ]])]
        private readonly HttpClientInterface $client,
    ) {
    }

    /**
     * Redeems a code for a role. A code the role already redeemed is not an error.
     *
     * @throws ElementagamesAuthException when the session is refused
     * @throws ElementagamesApiException  when Elementa refuses the code: an expired code with this site's message
     *                                    (Elementa's one does not say so), any other refusal with Elementa's message
     */
    public function exchange(ElementaSession $session, string $passportId, string $roleId, string $worldId, string $code): RedeemResult
    {
        $answer = $this->call('/server/index.php/gift/exchange', $this->authFields($session, $passportId, $roleId, $worldId) + [
            'code' => $code,
            'lang' => self::LANG,
            'utm_source' => self::UTM_UNKNOWN,
            'utm_medium' => self::UTM_UNKNOWN,
            'utm_campaign' => self::UTM_UNKNOWN,
        ]);

        return match ($answer['code']) {
            self::CODE_OK => new RedeemResult(RedeemResult::REDEEMED, $code, 'Code redeemed: the rewards arrive in the in-game mail.'),
            self::CODE_ALREADY_REDEEMED => new RedeemResult(RedeemResult::ALREADY_REDEEMED, $code, $answer['desc'] ?? 'This code was already redeemed.'),
            self::CODE_REQUIREMENTS_NOT_MET => throw new ElementagamesApiException('This code cannot be redeemed: it has expired, or this role does not meet its requirements.', $answer['code']),
            default => throw $this->failure($answer, 'Code redemption failed'),
        };
    }

    /**
     * One page of the codes redeemed by a role (every source: this site, the official page, the game).
     *
     * @throws ElementagamesAuthException when the session is refused
     */
    public function history(ElementaSession $session, string $passportId, string $roleId, string $worldId, int $page): GiftHistoryPage
    {
        $answer = $this->call('/server/index.php/gift/history', $this->authFields($session, $passportId, $roleId, $worldId) + [
            'page' => max(1, $page),
            'lang' => self::LANG,
        ]);
        if ($answer['code'] !== self::CODE_OK) {
            throw $this->failure($answer, 'Could not read the redemption history');
        }

        $data = is_array($answer['data']) ? $answer['data'] : [];
        $items = [];
        foreach ((array) ($data['list'] ?? []) as $row) {
            $item = is_array($row) ? GiftRedemption::fromAnswer($row) : null;
            if ($item !== null) {
                $items[] = $item;
            }
        }

        $int = static fn (mixed $value, int $default): int => is_numeric($value) ? (int) $value : $default;

        return new GiftHistoryPage(
            $items,
            $int($data['total'] ?? null, count($items)),
            $int($data['page'] ?? null, max(1, $page)),
            $int($data['limit'] ?? null, 10),
        );
    }

    /**
     * @return array<string, string>
     */
    private function authFields(ElementaSession $session, string $passportId, string $roleId, string $worldId): array
    {
        return [
            'channelToken' => $session->channelToken,
            'channelName' => self::CHANNEL_NAME,
            'heiToken' => $session->heiToken,
            'passportId' => $passportId,
            'roleId' => $roleId,
            'worldId' => $worldId,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{code: int, desc: ?string, data: mixed}
     */
    private function call(string $path, array $payload): array
    {
        try {
            $response = $this->client->request('POST', $path, ['json' => $payload]);
            $statusCode = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (HttpClientExceptionInterface) {
            throw new ElementagamesUnavailableException();
        }

        if ($statusCode >= 400) {
            throw new ElementagamesUnavailableException();
        }

        $answer = json_decode($body, true);
        if (!is_array($answer) || !isset($answer['code']) || !is_numeric($answer['code'])) {
            throw new ElementagamesUnavailableException();
        }

        $code = (int) $answer['code'];
        if ($code === self::CODE_VERIFICATION_FAILED) {
            throw new ElementagamesAuthException(apiCode: $code);
        }

        $desc = is_scalar($answer['desc'] ?? null) && trim((string) $answer['desc']) !== '' ? trim((string) $answer['desc']) : null;

        return ['code' => $code, 'desc' => $desc, 'data' => $answer['data'] ?? null];
    }

    /**
     * @param array{code: int, desc: ?string, data: mixed} $answer
     */
    private function failure(array $answer, string $prefix): ElementagamesApiException
    {
        return new ElementagamesApiException(
            $answer['desc'] !== null ? $answer['desc'] : sprintf('%s (code %d).', $prefix, $answer['code']),
            $answer['code'],
        );
    }
}
