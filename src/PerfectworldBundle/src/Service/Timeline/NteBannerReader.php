<?php

namespace App\PerfectworldBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Service\Irminsul\IrminsulClient;
use App\GamesBundle\Service\Irminsul\IrminsulPhaseNormalizer;
use App\GamesBundle\Service\Irminsul\IrminsulTimeRules;
use App\GamesBundle\Service\Timeline\TimelineReaderInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Banners of Neverness to Everness from irminsul.gg. Not from the catalog, which is not rebuilt while NTE_Assets holds
 * the Chinese version, for weeks at times.
 */
class NteBannerReader implements TimelineReaderInterface
{
    private const string IRMINSUL_GAME = 'nte';

    private const array FILES = [
        TimelineItem::CATEGORY_CHARACTER => IrminsulClient::FILE_BANNER_CHARACTERS,
        TimelineItem::CATEGORY_WEAPON => IrminsulClient::FILE_BANNER_WEAPONS,
    ];

    public function __construct(
        private readonly IrminsulClient $irminsulClient,
        private readonly IrminsulPhaseNormalizer $normalizer,
        #[Target('perfectworld')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public function getProvider(): string
    {
        return 'perfectworld';
    }

    public function getGame(): string
    {
        return 'nte';
    }

    public function getKinds(): array
    {
        return [TimelineKind::Banner];
    }

    public function read(): array
    {
        $items = [];
        foreach (self::FILES as $category => $file) {
            $phases = $this->normalizer->normalize($this->irminsulClient->fetch(self::IRMINSUL_GAME, $file), $category, IrminsulTimeRules::nte(), $this->logger);
            // The rate-ups are the featured S items only
            array_push($items, ...TimelineItem::fromPhases(array_map(static fn (array $phase): array => [...$phase, 'featured' => $phase['rate_ups']], $phases), $category));
        }

        return $items;
    }
}
