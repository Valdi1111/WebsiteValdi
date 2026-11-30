<?php

namespace App\Tests\KurogamesBundle\Service;

use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\KurogamesBundle;
use App\KurogamesBundle\Service\WutheringWavesService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class WutheringWavesServiceTest extends TestCase
{
    public function testIdentity(): void
    {
        $service = new WutheringWavesService(new NullLogger());

        $this->assertSame(3, WutheringWavesService::getGameId());
        $this->assertSame('wuwa', WutheringWavesService::getGameBiz());
        $this->assertSame('Wuthering Waves', $service->getGameName());
        $this->assertSame(['America', 'Europe', 'Asia', 'HMT', 'SEA'], $service->getRegions());
        $this->assertSame($service->getRegions(), array_keys(KurogamesBundle::DEFAULT_TIMEZONES));
    }

    /**
     * @return iterable<string, array{string, string, string, int}>
     */
    public static function regions(): iterable
    {
        yield 'America' => ['America', '591d6af3a3090d8ea00d8f86cf6d7501', '500000001', -5 * 3600];
        yield 'Europe' => ['Europe', '6eb2a235b30d05efd77bedb5cf60999e', '600000001', 3600];
        yield 'Asia' => ['Asia', '86d52186155b148b5c138ceb41be9650', '700000001', 8 * 3600];
        yield 'HMT' => ['HMT', '919752ae5ea09c1ced910dd668a63ffb', '800000001', 8 * 3600];
        yield 'SEA' => ['SEA', '10cd7254d57e58ae560b15d51e34b4c8', '900000001', 8 * 3600];
    }

    #[DataProvider('regions')]
    public function testRegionHelpers(string $region, string $serverId, string $gameUid, int $offset): void
    {
        $service = new WutheringWavesService(new NullLogger());

        $this->assertSame($serverId, $service->getServerId($region));
        $this->assertSame($region, $service->getRegionForServerId($serverId));
        $this->assertSame($region, $service->getRegionForUid($gameUid));
        // Fixed offset, summer and winter alike
        $this->assertSame($offset, $service->getServerTimezone($region)->getOffset(new \DateTimeImmutable('2026-07-01 12:00:00 UTC')));
        $this->assertSame($offset, $service->getServerTimezone($region)->getOffset(new \DateTimeImmutable('2026-12-01 12:00:00 UTC')));
    }

    public function testUnknownValues(): void
    {
        $service = new WutheringWavesService(new NullLogger());

        $this->assertNull($service->getServerId('Mars'));
        $this->assertNull($service->getServerId(null));
        $this->assertNull($service->getRegionForServerId('unknown'));
        $this->assertNull($service->getRegionForUid('100000001'));
        $this->assertNull($service->getRegionForUid(''));
        $this->assertNull($service->getRegionForUid(null));

        $this->expectException(\InvalidArgumentException::class);
        $service->getServerTimezone('Mars');
    }

    public function testConfiguredTimezoneWins(): void
    {
        $service = new WutheringWavesService(new NullLogger(), ['Europe' => 'Europe/Rome']);

        $this->assertSame('Europe/Rome', $service->getServerTimezone('Europe')->getName());
        $this->assertSame('Etc/GMT-8', $service->getServerTimezone('Asia')->getName());
    }

    public function testProfileTimezoneKeyIsItsRegion(): void
    {
        $profile = (new KurogamesGameProfile())->setRegion('Europe')->updateParsedRegion()->updateParsedTimezone();
        $this->assertSame('Europe', $profile->getParsedRegion());
        $this->assertSame('Europe', $profile->getParsedTimezone());

        $profile->setRegion('Mars')->updateParsedRegion()->updateParsedTimezone();
        $this->assertSame('Mars', $profile->getParsedRegion());
        $this->assertSame('UTC', $profile->getParsedTimezone());
    }
}
