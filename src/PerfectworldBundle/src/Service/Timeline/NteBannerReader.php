<?php

namespace App\PerfectworldBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Service\Irminsul\IrminsulClient;
use App\GamesBundle\Service\Irminsul\IrminsulPhaseNormalizer;
use App\GamesBundle\Service\Irminsul\IrminsulTimeRules;
use App\GamesBundle\Service\Timeline\TimelineReaderInterface;
use App\PerfectworldBundle\Service\Catalog\NteCatalog;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Banners of Neverness to Everness from irminsul.gg. Not from the catalog, which is not rebuilt while NTE_Assets holds
 * the Chinese version, for weeks at times: it only gives the ids for the icons, which a new item can lack until then.
 */
class NteBannerReader implements TimelineReaderInterface
{
    private const string IRMINSUL_GAME = 'nte';

    private const array FILES = [
        TimelineItem::CATEGORY_CHARACTER => IrminsulClient::FILE_BANNER_CHARACTERS,
        TimelineItem::CATEGORY_WEAPON => IrminsulClient::FILE_BANNER_WEAPONS,
    ];

    private const array TYPES = [
        TimelineItem::CATEGORY_CHARACTER => NteCatalog::TYPE_CHARACTER,
        TimelineItem::CATEGORY_WEAPON => NteCatalog::TYPE_ARC,
    ];

    public function __construct(
        private readonly IrminsulClient $irminsulClient,
        private readonly IrminsulPhaseNormalizer $normalizer,
        #[Target('perfectworld')]
        private readonly LoggerInterface $logger,
        private readonly NteCatalog $catalog,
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
            array_push($items, ...TimelineItem::fromPhases(array_map(fn (array $phase): array => [...$phase, 'featured' => array_map(
                fn (string $name): array => ['item_id' => $this->catalog->findByName($name, self::TYPES[$category])['id'] ?? null, 'name' => $name],
                $phase['rate_ups'],
            )], $phases), $category));
        }

        return $items;
    }
}
