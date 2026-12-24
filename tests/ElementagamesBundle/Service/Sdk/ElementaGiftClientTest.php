<?php

namespace App\Tests\ElementagamesBundle\Service\Sdk;

use App\ElementagamesBundle\Exception\ElementagamesApiException;
use App\ElementagamesBundle\Exception\ElementagamesAuthException;
use App\ElementagamesBundle\Exception\ElementagamesUnavailableException;
use App\ElementagamesBundle\Model\Gift\RedeemResult;
use App\ElementagamesBundle\Model\Sdk\ElementaSession;
use App\ElementagamesBundle\Service\Sdk\ElementaGiftClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class ElementaGiftClientTest extends TestCase
{
    /** @var list<array{method: string, url: string, body: array<string, mixed>}> */
    private array $requests = [];

    /**
     * @param list<MockResponse|\Closure> $responses
     */
    private function createClient(array $responses): ElementaGiftClient
    {
        $queue = $responses;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$queue): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => json_decode($options['body'], true)];
            $next = array_shift($queue);

            return $next instanceof \Closure ? $next() : $next;
        }, 'https://silverpalace.elementagames.com');

        return new ElementaGiftClient($http);
    }

    private static function session(): ElementaSession
    {
        return new ElementaSession('channel-token', 'hei-token', 'udid-1');
    }

    private static function json(array $answer, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($answer), ['http_code' => $status]);
    }

    public function testExchangeSendsTheSessionTheRoleAndTheCode(): void
    {
        $client = $this->createClient([self::json(['code' => 0, 'desc' => 'ok', 'data' => ''])]);

        $result = $client->exchange(self::session(), '880000000001', '4000000001', '978', 'SP777');

        self::assertSame(RedeemResult::REDEEMED, $result->status);
        self::assertSame('SP777', $result->code);
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertSame('https://silverpalace.elementagames.com/server/index.php/gift/exchange', $this->requests[0]['url']);
        self::assertSame([
            'channelToken' => 'channel-token',
            'channelName' => 'email',
            'heiToken' => 'hei-token',
            'passportId' => '880000000001',
            'roleId' => '4000000001',
            'worldId' => '978',
            'code' => 'SP777',
            'lang' => 'en-us',
            'utm_source' => 'unknown',
            'utm_medium' => 'unknown',
            'utm_campaign' => 'unknown',
        ], $this->requests[0]['body']);
    }

    /**
     * Real answer for a code the role already redeemed: HTTP 200, code -19.
     */
    public function testAnAlreadyRedeemedCodeIsNotAnError(): void
    {
        $client = $this->createClient([self::json(['code' => -19, 'desc' => 'Sorry, you already own this item and cannot redeem it again.', 'data' => ''])]);

        $result = $client->exchange(self::session(), '880000000001', '4000000001', '978', 'SP777');

        self::assertSame(RedeemResult::ALREADY_REDEEMED, $result->status);
        self::assertSame('Sorry, you already own this item and cannot redeem it again.', $result->message);
    }

    public function testARefusedCodeCarriesTheMessageOfElementa(): void
    {
        $client = $this->createClient([self::json(['code' => -7, 'desc' => 'The code does not exist.', 'data' => ''])]);

        try {
            $client->exchange(self::session(), '880000000001', '4000000001', '978', 'NOPE1234');
            self::fail('Expected an ElementagamesApiException.');
        } catch (ElementagamesApiException $e) {
            self::assertNotInstanceOf(ElementagamesAuthException::class, $e);
            self::assertSame('The code does not exist.', $e->getMessage());
            self::assertSame(-7, $e->getApiCode());
            self::assertSame(422, $e->getStatusCode());
        }
    }

    /**
     * Real answer for an expired code, redeemed before or not: HTTP 200, code -15. Elementa's message does not say that
     * the code expired, so this site's own message is shown.
     */
    public function testAnExpiredCodeIsRefusedWithAClearMessage(): void
    {
        $client = $this->createClient([self::json(['code' => -15, 'desc' => 'Sorry, you do not currently meet the requirements for this code.', 'data' => ''])]);

        try {
            $client->exchange(self::session(), '880000000001', '4000000001', '978', 'SILVERPALACESPB');
            self::fail('Expected an ElementagamesApiException.');
        } catch (ElementagamesApiException $e) {
            self::assertNotInstanceOf(ElementagamesAuthException::class, $e);
            self::assertSame('This code cannot be redeemed: it has expired, or this role does not meet its requirements.', $e->getMessage());
            self::assertSame(ElementaGiftClient::CODE_REQUIREMENTS_NOT_MET, $e->getApiCode());
            self::assertSame(422, $e->getStatusCode());
        }
    }

    public function testARefusalWithoutMessageNamesTheCode(): void
    {
        $client = $this->createClient([self::json(['code' => -8, 'data' => ''])]);

        $this->expectException(ElementagamesApiException::class);
        $this->expectExceptionMessage('Code redemption failed (code -8).');

        $client->exchange(self::session(), '880000000001', '4000000001', '978', 'NOPE1234');
    }

    /**
     * Real answer for a channelToken replaced by a newer login: code -3 "Verification Failed".
     */
    public function testVerificationFailedIsARefusedSession(): void
    {
        $client = $this->createClient([self::json(['code' => -3, 'desc' => 'Verification Failed', 'data' => ''])]);

        try {
            $client->history(self::session(), '880000000001', '4000000001', '978', 1);
            self::fail('Expected an ElementagamesAuthException.');
        } catch (ElementagamesAuthException $e) {
            self::assertSame(-3, $e->getApiCode());
            self::assertSame(409, $e->getStatusCode());
        }
    }

    /**
     * @return iterable<string, array{\Closure(): MockResponse}>
     */
    public static function outageProvider(): iterable
    {
        yield 'server error' => [static fn (): MockResponse => new MockResponse('oops', ['http_code' => 503])];
        yield 'rate limited' => [static fn (): MockResponse => new MockResponse('', ['http_code' => 429])];
        yield 'not json' => [static fn (): MockResponse => new MockResponse('<html>maintenance</html>')];
        yield 'json without code' => [static fn (): MockResponse => new MockResponse('{"desc":"?"}')];
        yield 'transport error' => [static fn (): MockResponse => throw new TransportException('Could not resolve host')];
    }

    #[DataProvider('outageProvider')]
    public function testUnreadableAnswersAreOutages(\Closure $response): void
    {
        $client = $this->createClient([$response]);

        try {
            $client->exchange(self::session(), '880000000001', '4000000001', '978', 'SP777');
            self::fail('Expected an ElementagamesUnavailableException.');
        } catch (ElementagamesUnavailableException $e) {
            self::assertSame(502, $e->getStatusCode());
            self::assertNull($e->getPrevious());
        }
    }

    /**
     * Real answer shape: times without timezone (the gift site's UTC+8 clock), newest first.
     */
    public function testHistoryReadsTheRowsAsElementaSendsThem(): void
    {
        $client = $this->createClient([self::json(['code' => 0, 'desc' => 'ok', 'data' => [
            'list' => [
                ['id' => 362674, 'code' => 'SILVERGIFT', 'role_id' => '4000000001', 'world_id' => '978', 'created_at' => '2026-12-15 01:21:13'],
                ['id' => 362649, 'code' => 'SP1214', 'role_id' => '4000000001', 'world_id' => '978', 'created_at' => '2026-12-15 01:21:08'],
                ['id' => 1, 'code' => '', 'created_at' => '2026-12-15 01:00:00'],
                ['id' => 362600, 'code' => 'SP0230', 'created_at' => '2026-02-30 10:00:00'],
                ['id' => 362599, 'code' => 'SPNOTIME'],
            ],
            'total' => 12,
            'page' => 2,
            'limit' => 10,
        ]])]);

        $page = $client->history(self::session(), '880000000001', '4000000001', '978', 2);

        self::assertSame('https://silverpalace.elementagames.com/server/index.php/gift/history', $this->requests[0]['url']);
        self::assertSame(2, $this->requests[0]['body']['page']);
        self::assertSame('en-us', $this->requests[0]['body']['lang']);
        self::assertArrayNotHasKey('code', $this->requests[0]['body']);
        self::assertSame(12, $page->total);
        self::assertSame(2, $page->page);
        self::assertSame(10, $page->limit);
        self::assertCount(4, $page->items, 'a row without code is skipped');
        self::assertSame('362674', $page->items[0]->id);
        self::assertSame('SILVERGIFT', $page->items[0]->code);
        self::assertSame('2026-12-15T01:21:13+08:00', $page->items[0]->redeemedAt?->format(\DateTimeInterface::ATOM));
        self::assertSame('2026-12-14 17:21:13', $page->items[0]->redeemedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'read as UTC+8');
        self::assertNull($page->items[2]->redeemedAt, 'an impossible date is not rolled over');
        self::assertNull($page->items[3]->redeemedAt, 'a row without time keeps its code');
    }

    public function testHistoryPageNeverGoesBelowOne(): void
    {
        $client = $this->createClient([self::json(['code' => 0, 'data' => ['list' => []]])]);

        $page = $client->history(self::session(), '880000000001', '4000000001', '978', 0);

        self::assertSame(1, $this->requests[0]['body']['page']);
        self::assertSame([], $page->items);
        self::assertSame(0, $page->total);
        self::assertSame(1, $page->page);
    }
}
