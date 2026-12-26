<?php

namespace App\CoreBundle\Service\Mercure;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mercure\Hub;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\Jwt\TokenProviderInterface;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Mercure\Update;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The default Mercure hub (same URL, same JWT), but with short HTTP timeouts for publishing: a hub that hangs must
 * not hold a web request or a worker for the socket timeout (see src/CoreBundle/src/Service/Mercure/README.md).
 * Publishers inject it with #[Autowire(service: QuickHub::class)] HubInterface; they still catch the errors.
 *
 * The real hub is built on the first use, so a missing hub configuration only fails the publish that needs it.
 */
class QuickHub implements HubInterface
{
    /** Seconds without data before giving up */
    public const float TIMEOUT = 2.0;
    /** Seconds for the whole request */
    public const float MAX_DURATION = 3.0;

    private ?HubInterface $hub = null;

    public function __construct(
        private readonly HubRegistry          $registry,
        private readonly ?HttpClientInterface $httpClient = null,
    ) {
    }

    public function getUrl(): string
    {
        return $this->hub()->getUrl();
    }

    public function getPublicUrl(): string
    {
        return $this->hub()->getPublicUrl();
    }

    public function getProvider(): TokenProviderInterface
    {
        return $this->hub()->getProvider();
    }

    public function getFactory(): ?TokenFactoryInterface
    {
        return $this->hub()->getFactory();
    }

    public function getProtocolVersion(): ProtocolVersion
    {
        return $this->hub()->getProtocolVersion();
    }

    public function getCookieName(): string
    {
        return $this->hub()->getCookieName();
    }

    public function publish(Update $update): string
    {
        return $this->hub()->publish($update);
    }

    private function hub(): HubInterface
    {
        if ($this->hub === null) {
            $default = $this->registry->getHub();
            $client = ($this->httpClient ?? HttpClient::create())->withOptions(['timeout' => self::TIMEOUT, 'max_duration' => self::MAX_DURATION]);
            $this->hub = new Hub($default->getUrl(), $default->getProvider(), $default->getFactory(), $default->getPublicUrl(), $client, $default->getCookieName(), $default->getProtocolVersion());
        }

        return $this->hub;
    }
}
