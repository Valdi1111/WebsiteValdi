<?php

namespace App\Tests\HoyoverseBundle\Service\Pull;

use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Exception\HoyolabException;
use App\HoyoverseBundle\Service\GenshinImpactService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The error of a failed pulls request is logged, stored with the failed message and shown in the pull operation: it
 * must not hold the authkey of the request URL, in its own message or in a previous exception.
 */
class HoyoversePullFetchErrorTest extends TestCase
{
    public function testTheErrorOfAFailedRequestDoesNotHoldTheAuthkey(): void
    {
        $service = new GenshinImpactService(new NullLogger());
        // Not JSON: the HttpClient error quotes the whole URL
        $service->setHoyolabClient(new MockHttpClient(new MockResponse('<html>Bad gateway</html>', ['http_code' => 502])));
        $profile = (new HoyoverseGameProfile())->setGameBiz(GenshinImpactService::GAME_BIZ)->setNickname('Traveler');

        try {
            $service->fetchPullsPage($profile, '301', 'S3cretAuthkeyOfTheAccount+/==');
            $this->fail('An answer that is not JSON must fail the request.');
        } catch (HoyolabException $e) {
            $this->assertStringContainsString('Failed to fetch gacha logs for Traveler: ', $e->getMessage());
            $this->assertStringContainsString('&authkey=***&', $e->getMessage());
            $this->assertStringNotContainsString('S3cretAuthkeyOfTheAccount', (string) $e);
        }
    }
}
