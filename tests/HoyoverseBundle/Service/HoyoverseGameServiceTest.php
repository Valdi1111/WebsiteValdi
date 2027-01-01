<?php

namespace App\Tests\HoyoverseBundle\Service;

use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Exception\CodeRedeemFailedException;
use App\HoyoverseBundle\Model\Notes\GenshinImpactNotes;
use App\HoyoverseBundle\Model\Notes\HonkaiStarRailNotes;
use App\HoyoverseBundle\Model\Notes\ZenlessZoneZeroNotes;
use App\HoyoverseBundle\Model\ParsedCookie;
use App\HoyoverseBundle\Model\RedeemableCode;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\HonkaiImpact3rdService;
use App\HoyoverseBundle\Service\HonkaiStarRailService;
use App\HoyoverseBundle\Service\TearsOfThemisService;
use App\HoyoverseBundle\Service\ZenlessZoneZeroService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class HoyoverseGameServiceTest extends TestCase
{
    public function testHonkaiStarRailServiceMetadata(): void
    {
        $service = new HonkaiStarRailService(new NullLogger());

        $this->assertSame(6, HonkaiStarRailService::getGameId());
        $this->assertSame('hkrpg_global', HonkaiStarRailService::getGameBiz());
        $this->assertSame('Honkai: Star Rail', $service->getGameName());
        $this->assertSame(300, $service->getMaxStamina());
        $this->assertSame(360, $service->getRegenRate());
        $this->assertSame(HonkaiStarRailNotes::class, $service->getNotesClass());
        $this->assertStringContainsString('hkrpg', $service->getUrlNotes());
        $this->assertSame('/codes/starrail', $service->getRedeemCodesPath());
    }

    public function testZenlessZoneZeroServiceMetadata(): void
    {
        $service = new ZenlessZoneZeroService(new NullLogger());

        $this->assertSame(8, ZenlessZoneZeroService::getGameId());
        $this->assertSame('nap_global', ZenlessZoneZeroService::getGameBiz());
        $this->assertSame('Zenless Zone Zero', $service->getGameName());
        $this->assertSame(300, $service->getMaxStamina());
        $this->assertSame(360, $service->getRegenRate());
        $this->assertSame(ZenlessZoneZeroNotes::class, $service->getNotesClass());
        $this->assertStringContainsString('zzz', $service->getUrlNotes());
        $this->assertSame('/codes/zenless', $service->getRedeemCodesPath());
    }

    public function testGenshinImpactServiceMetadata(): void
    {
        $service = new GenshinImpactService(new NullLogger());

        $this->assertSame(2, GenshinImpactService::getGameId());
        $this->assertSame('hk4e_global', GenshinImpactService::getGameBiz());
        $this->assertSame('Genshin Impact', $service->getGameName());
        $this->assertSame(200, $service->getMaxStamina());
        $this->assertSame(480, $service->getRegenRate());
        $this->assertSame(GenshinImpactNotes::class, $service->getNotesClass());
        $this->assertStringContainsString('genshin', $service->getUrlNotes());
        $this->assertSame('/codes/genshin', $service->getRedeemCodesPath());
    }

    public function testHonkaiImpact3rdServiceMetadata(): void
    {
        $service = new HonkaiImpact3rdService(new NullLogger());

        $this->assertSame(1, HonkaiImpact3rdService::getGameId());
        $this->assertSame('bh3_global', HonkaiImpact3rdService::getGameBiz());
        $this->assertSame('Honkai Impact 3rd', $service->getGameName());
        $this->assertSame('/mihoyo/honkai/codes', $service->getRedeemCodesPath());
    }

    public function testTearsOfThemisServiceMetadata(): void
    {
        $service = new TearsOfThemisService(new NullLogger());

        $this->assertSame(0, TearsOfThemisService::getGameId());
        $this->assertSame('nxx_global', TearsOfThemisService::getGameBiz());
        $this->assertSame('Tears of Themis', $service->getGameName());
        $this->assertSame('/mihoyo/themis/codes', $service->getRedeemCodesPath());
    }

    public function testMalformedJsonIncludesHttpStatusCodeInLogAndException(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('(HTTP 530)'),
                $this->callback(fn (array $context): bool => ($context['status'] ?? null) === 530
                    && ($context['raw_content'] ?? null) === '<html>Cloudflare 1033</html>')
            );

        $service = new GenshinImpactService($logger);
        $service->setHoyolabClient(new MockHttpClient([
            new MockResponse('<html>Cloudflare 1033</html>', ['http_code' => 530]),
        ]));
        $account = new RuntimeAccountData()->setParsedCookie(new ParsedCookie())->setGameProfile(new HoyoverseGameProfile());

        try {
            $service->redeemCode($account, new RedeemableCode()->setCode('GENSHINGIFT'));
            $this->fail('Expected CodeRedeemFailedException to be thrown.');
        } catch (CodeRedeemFailedException $e) {
            $this->assertSame(530, $e->getHoyolabStatusCode());
            $this->assertStringStartsWith('Malformed JSON response (HTTP 530):', $e->getMessage());
        }
    }
}
