<?php

namespace App\GamesBundle\Service\Status;

use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Keeps the calls of a game API within LiveReadDeadline, without retries: each one would get the whole time again, and
 * a "Retry-After" header can ask for more than that.
 *
 * It decorates the clients of the provider bundles that read the live data (services.yaml of the bundle), which must
 * have "retry_failed": only RetryableHttpClient knows the option "max_retries".
 */
class LiveReadHttpClient implements HttpClientInterface, ResetInterface
{
    use DecoratorTrait;

    public function __construct(
        private HttpClientInterface $client,
        private readonly LiveReadDeadline $deadline,
    ) {
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $secondsLeft = $this->deadline->getSecondsLeft();
        if ($secondsLeft !== null) {
            $options = ['max_duration' => $secondsLeft, 'max_retries' => 0] + $options;
        }

        return $this->client->request($method, $url, $options);
    }
}
