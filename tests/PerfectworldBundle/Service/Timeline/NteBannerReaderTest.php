<?php

namespace App\Tests\PerfectworldBundle\Service\Timeline;

use App\GamesBundle\Service\Irminsul\IrminsulClient;
use App\GamesBundle\Service\Irminsul\IrminsulPhaseNormalizer;
use App\PerfectworldBundle\Service\Catalog\NteCatalog;
use App\PerfectworldBundle\Service\Timeline\NteBannerReader;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

class NteBannerReaderTest extends TestCase
{
    public function testBannersComeFromIrminsulAndTheirIdsFromTheCatalog(): void
    {
        // Iroi has a cosmetic with the same name, and Nitsa is not in the catalog yet
        $catalog = new NteCatalog(new ArrayAdapter());
        $item = static fn (string $id, string $name, string $type): array => ['id' => $id, 'name' => $name, 'type' => $type, 'rank' => 'S', 'icon_path' => null];
        $catalog->save(['sha' => null, 'version' => null, 'built_at' => null, 'avatars' => [], 'pools' => [], 'banners' => [], 'items' => [
            'fashion_1' => $item('Fashion_1', 'Iroi', NteCatalog::TYPE_COSMETIC),
            '1050' => $item('1050', 'Iroi', NteCatalog::TYPE_CHARACTER),
            'fork_queen' => $item('fork_Queen', 'e8=Q#', NteCatalog::TYPE_ARC),
        ]]);
        $phase = static fn (array $rateUps): array => ['id' => 1, 'version' => '1.6.1', 'start' => '2026-12-23 11:00:00 UTC+8', 'end' => '2027-01-13 05:59:59 UTC+8', 'rateUps' => $rateUps];
        $client = new MockHttpClient([new JsonMockResponse([$phase(['Nitsa', 'Iroi'])]), new JsonMockResponse([$phase(['E8=Q#'])])], 'https://api.irminsul.gg');

        $items = new NteBannerReader(new IrminsulClient($client), new IrminsulPhaseNormalizer(new NullLogger()), new NullLogger(), $catalog)->read();

        $this->assertSame(['character:1.6.1', 'weapon:1.6.1'], array_column($items, 'key'));
        $this->assertSame(['Nitsa, Iroi', 'E8=Q#'], array_column($items, 'name'));
        $this->assertSame([[['item_id' => null, 'name' => 'Nitsa'], ['item_id' => '1050', 'name' => 'Iroi']], [['item_id' => 'fork_Queen', 'name' => 'E8=Q#']]], array_column($items, 'featured'));
        $this->assertSame('2027-01-13T05:59:59+08:00', $items[0]->end->toInstant(new \DateTimeZone('+01:00'))->format(\DateTimeInterface::ATOM));
    }
}
