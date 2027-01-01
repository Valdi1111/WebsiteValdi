<?php

namespace App\ElementagamesBundle\Service\Catalog;

use App\ElementagamesBundle\Service\SilverPalaceService;
use App\GamesBundle\Service\PullImageWarmup;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Rebuilds and saves the Silver Palace catalog (used by elementagames:sp-catalog:update and the scheduled
 * catalog_update task). No backfill is needed: the items are looked up when the pulls are read. Then the worker makes the
 * images that are not there.
 */
class SpCatalogUpdater
{
    public function __construct(
        private readonly SpCatalogBuilder $builder,
        private readonly SpCatalog $catalog,
        #[Target('elementagames.sp')]
        private readonly LoggerInterface $logger,
        private readonly PullImageWarmup $images,
    ) {
    }

    /**
     * @return array{built_at: string, items: int, new_items: int, characters: int, motives: int}
     *
     * @throws \RuntimeException when the build is aborted (the previous catalog is kept)
     */
    public function update(): array
    {
        $previous = $this->catalog->all()['items'];

        try {
            $catalog = $this->builder->build();
        } catch (\RuntimeException $e) {
            $this->logger->error('Silver Palace catalog update aborted, previous catalog kept', ['error' => $e->getMessage()]);

            throw new \RuntimeException(sprintf('Silver Palace catalog update aborted, previous catalog kept: %s', $e->getMessage()), 0, $e);
        }

        // The items missing from an incomplete answer are kept: stored pulls may have them
        $catalog['items'] += $previous;
        $this->catalog->save($catalog);

        $types = array_count_values(array_column($catalog['items'], 'type'));
        $result = [
            'built_at' => $catalog['built_at'],
            'items' => count($catalog['items']),
            'new_items' => count(array_diff_key($catalog['items'], $previous)),
            'characters' => $types[SpCatalog::TYPE_CHARACTER],
            'motives' => $types[SpCatalog::TYPE_MOTIVE],
        ];
        $this->logger->info('Silver Palace catalog updated from sp.everness.info', $result);
        $this->images->start(SilverPalaceService::GAME_BIZ);

        return $result;
    }
}
