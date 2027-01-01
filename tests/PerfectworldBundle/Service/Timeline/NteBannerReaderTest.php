<?php

namespace App\Tests\PerfectworldBundle\Service\Timeline;

use App\GamesBundle\Service\Irminsul\IrminsulClient;
use App\GamesBundle\Service\Irminsul\IrminsulPhaseNormalizer;
use App\PerfectworldBundle\Service\Timeline\NteBannerReader;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

class NteBannerReaderTest extends TestCase
{
    public function testBannersComeFromIrminsulWithoutTheCatalog(): void
    {
        $phase = static fn (array $rateUps): array => ['id' => 1, 'version' => '1.6.1', 'start' => '2026-12-23 11:00:00 UTC+8', 'end' => '2027-01-13 05:59:59 UTC+8', 'rateUps' => $rateUps];
        $client = new MockHttpClient([new JsonMockResponse([$phase(['Nitsa', 'Iroi'])]), new JsonMockResponse([$phase(['E8=Q#'])])], 'https://api.irminsul.gg');

        $items = new NteBannerReader(new IrminsulClient($client), new IrminsulPhaseNormalizer(new NullLogger()), new NullLogger())->read();

        $this->assertSame(['character:1.6.1', 'weapon:1.6.1'], array_column($items, 'key'));
        $this->assertSame(['Nitsa, Iroi', 'E8=Q#'], array_column($items, 'name'));
        $this->assertSame('2027-01-13T05:59:59+08:00', $items[0]->end->toInstant(new \DateTimeZone('+01:00'))->format(\DateTimeInterface::ATOM));
    }
}
