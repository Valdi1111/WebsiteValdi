<?php

namespace App\Tests\GamesBundle;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * One worker runs the tasks of every provider: a game API that does not answer holds it for a short time, and no
 * request that changes something (check-in, redemption, login) is sent twice by the HTTP client.
 */
class GameApiClientsTest extends KernelTestCase
{
    /** @var list<array<string, mixed>> options of each request that left */
    private array $requests = [];

    /**
     * @param array<string, string> $headers of the answer
     */
    private function request(string $client, string $method, int $status, array $headers = []): void
    {
        static::getContainer()->set('http_client.transport', new MockHttpClient(function (string $method, string $url, array $options) use ($status, $headers): MockResponse {
            $this->requests[] = $options;

            return new MockResponse('{}', ['http_code' => $status, 'response_headers' => $headers]);
        }));
        // The others have a base URI, and apply their options only to it
        $url = $client === 'hoyoverse.hoyolab.client' ? 'https://sg-hk4e-api.hoyolab.com/event' : '/event';
        $response = static::getContainer()->get($client)->request($method, $url);
        self::assertSame($status, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function requestsSentOnce(): iterable
    {
        foreach (['hoyoverse.hoyolab.client', 'gryphline.as.client', 'gryphline.skport.client'] as $client) {
            foreach ([429, 500, 502, 503, 504] as $status) {
                yield "$client POST $status" => [$client, 'POST', $status];
            }
            // The Retry-After of the answer would be waited for
            foreach ([429, 503] as $status) {
                yield "$client GET $status" => [$client, 'GET', $status];
            }
        }
    }

    #[DataProvider('requestsSentOnce')]
    public function testTheHttpClientDoesNotRepeatTheRequest(string $client, string $method, int $status): void
    {
        // If the request were repeated, the client would first wait for these seconds
        $this->request($client, $method, $status, ['Retry-After' => '2']);

        self::assertCount(1, $this->requests);
    }

    public function testAReadThatTheServerCouldNotAnswerIsRepeatedOnce(): void
    {
        $this->request('hoyoverse.hoyolab.client', 'GET', 502);

        self::assertCount(2, $this->requests);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function clients(): iterable
    {
        yield 'HoYoLAB' => ['hoyoverse.hoyolab.client'];
        yield 'Gryphline login' => ['gryphline.as.client'];
        yield 'SKPort' => ['gryphline.skport.client'];
        yield 'HoYoverse codes' => ['hoyoverse.redeemable_codes.client'];
        yield 'codes of the other providers' => ['games.redeemable_codes.client'];
    }

    #[DataProvider('clients')]
    public function testASilentServerIsLeftAfterTenSeconds(string $client): void
    {
        $this->request($client, 'GET', 200);

        self::assertEqualsWithDelta(10.0, $this->requests[0]['timeout'], 0.001);
    }
}
