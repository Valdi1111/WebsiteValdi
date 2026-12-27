<?php

namespace App\Tests\GamesBundle\Service\Status;

use App\GamesBundle\Service\Status\LiveReadDeadline;
use App\GamesBundle\Service\Status\LiveReadHttpClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;

/**
 * The calls of a game API share the time of the page that waits for them, and are not tried again. Everywhere else
 * they keep the timeouts and the retries of their client.
 */
class LiveReadHttpClientTest extends TestCase
{
    private MockClock $clock;
    private LiveReadDeadline $deadline;

    /** @var list<float|int> max_duration of each call sent, 0 for no limit */
    private array $maxDurations = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-26 12:00:00');
        $this->deadline = new LiveReadDeadline($this->clock);
    }

    /**
     * @param float $callSeconds how long each call takes
     */
    private function createClient(int $status = 200, float $callSeconds = 0): LiveReadHttpClient
    {
        $mock = new MockHttpClient(function (string $method, string $url, array $options) use ($status, $callSeconds): MockResponse {
            $this->maxDurations[] = $options['max_duration'];
            $this->clock->sleep($callSeconds);

            return new MockResponse('{}', ['http_code' => $status]);
        });

        return new LiveReadHttpClient(new RetryableHttpClient($mock, new GenericRetryStrategy(delayMs: 0), 3), $this->deadline);
    }

    public function testNoLimitOutsideAPage(): void
    {
        $client = $this->createClient(503);

        $this->assertSame(503, $client->request('GET', 'https://api.example.test/notes')->getStatusCode());

        $this->assertSame([0, 0, 0, 0], array_map(intval(...), $this->maxDurations), 'One call and 3 retries, without a limit');
        $this->assertNull($this->deadline->getSecondsLeft());
    }

    public function testCallsOfAPageShareItsTime(): void
    {
        $client = $this->createClient(callSeconds: 4);

        $this->deadline->run(10, function () use ($client): void {
            for ($i = 0; $i < 4; $i++) {
                $client->request('GET', 'https://api.example.test/endgame/' . $i)->getStatusCode();
            }
        });

        // Past the end the limit is not 0, which would be no limit at all
        $this->assertEqualsWithDelta([10, 6, 2, 0.001], $this->maxDurations, 0.0001);
        $this->assertGreaterThan(0, $this->maxDurations[3]);
    }

    public function testNoRetryWhileAPageWaits(): void
    {
        $client = $this->createClient(503);

        $status = $this->deadline->run(10, static fn (): int => $client->request('GET', 'https://api.example.test/notes')->getStatusCode());

        $this->assertSame(503, $status);
        $this->assertCount(1, $this->maxDurations);
    }

    public function testAFailedReadEndsTheLimitToo(): void
    {
        try {
            $this->deadline->run(10, static fn () => throw new \RuntimeException('failed'));
        } catch (\RuntimeException) {
        }

        $this->assertNull($this->deadline->getSecondsLeft());
    }
}
