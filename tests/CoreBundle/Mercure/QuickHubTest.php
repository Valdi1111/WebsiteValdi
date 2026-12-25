<?php

namespace App\Tests\CoreBundle\Mercure;

use App\CoreBundle\Service\Mercure\QuickHub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mercure\Hub;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\Update;

/**
 * The default hub with short timeouts: same URL and JWT, a publish bounded in time, and no hub built before it is used.
 */
class QuickHubTest extends TestCase
{
    public function testItPublishesToTheDefaultHubWithShortTimeouts(): void
    {
        $sent = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse('urn:uuid:1');
        });
        $hub = new QuickHub(new HubRegistry(new Hub('https://mercure.valdi.ovh/.well-known/mercure', new StaticTokenProvider('publisher.jwt.token'))), $client);

        self::assertSame('urn:uuid:1', $hub->publish(new Update('https://books.valdi.ovh/libraries/1/all', '{}', true)));
        self::assertSame('https://mercure.valdi.ovh/.well-known/mercure', $sent[0]['url']);
        self::assertSame(QuickHub::TIMEOUT, $sent[0]['options']['timeout']);
        self::assertSame(QuickHub::MAX_DURATION, $sent[0]['options']['max_duration']);
        self::assertContains('Authorization: Bearer publisher.jwt.token', $sent[0]['options']['headers']);
    }

    public function testTheHubIsBuiltOnlyWhenUsed(): void
    {
        // A missing hub configuration fails only the publish that needs it, not every service that injects the hub
        $default = $this->createMock(HubInterface::class);
        $default->expects($this->never())->method($this->anything());

        new QuickHub(new HubRegistry($default));
    }
}
