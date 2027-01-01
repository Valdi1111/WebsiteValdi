<?php

namespace App\KurogamesBundle\Service\Catalog;

use App\GamesBundle\Service\PullImageWarmup;
use App\KurogamesBundle\Service\WutheringWavesService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Rebuilds and saves the Wuthering Waves catalog (used by kurogames:ww-catalog:update and the scheduled
 * catalog_update task). No backfill is needed: names, icons and rate-up flags are read when the pulls are. Then the worker
 * makes the images of the items that are not there.
 */
class WwCatalogUpdater
{
    /**
     * Phases a list may lose in one rebuild without being taken for a truncated file: the source sometimes merges
     * or removes an entry, and refusing every decrease would keep the stored catalog for ever.
     */
    public const int MAX_PHASE_DECREASE = 2;

    public function __construct(
        private readonly WwCatalogBuilder $builder,
        private readonly WwCatalog $catalog,
        #[Target('kurogames.ww')]
        private readonly LoggerInterface $logger,
        private readonly PullImageWarmup $images,
    ) {
    }

    /**
     * @param bool $force Save the rebuilt catalog even when it has far fewer phases than the stored one
     *
     * @return array{built_at: string, live: ?string, latest: ?string, items: int, new_items: int, resonators: int, weapons: int, resonator_phases: int, weapon_phases: int, missing_previews: int, unresolved_names: int}
     *
     * @throws \RuntimeException when the build is aborted (the previous catalog is kept)
     */
    public function update(bool $force = false): array
    {
        $previous = $this->catalog->all();

        try {
            $catalog = $this->builder->build($previous['items']);
            // A truncated but valid file would otherwise replace the whole history until the next update
            foreach ($previous['phases'] as $type => $phases) {
                $built = count($catalog['phases'][$type] ?? []);
                $missing = count($phases) - $built;
                if ($missing <= 0) {
                    continue;
                }

                $decrease = sprintf('irminsul.gg returned %d %s phases, %d fewer than the %d of the stored catalog', $built, $type, $missing, count($phases));
                if (!$force && $missing > self::MAX_PHASE_DECREASE) {
                    throw new \RuntimeException($decrease.' (run kurogames:ww-catalog:update --force to accept it)');
                }
                // A few phases merged or removed by the source, or a decrease accepted by hand
                $this->logger->warning(sprintf('Wuthering Waves catalog: %s, accepted%s.', $decrease, $force ? ' (forced)' : ''));
            }
        } catch (\Throwable $e) {
            $this->logger->error('Wuthering Waves catalog update aborted, previous catalog kept', ['error' => $e->getMessage()]);

            throw new \RuntimeException(sprintf('Wuthering Waves catalog update aborted, previous catalog kept: %s', $e->getMessage()), 0, $e);
        }

        $this->catalog->save($catalog);
        // Counted on the stored catalog, which keeps only well-formed entries
        $saved = $this->catalog->all();
        $types = array_count_values(array_column($saved['items'], 'type'));
        $result = [
            'built_at' => (string) $saved['built_at'],
            'live' => $saved['versions']['live'],
            'latest' => $saved['versions']['latest'],
            'items' => count($saved['items']),
            'new_items' => count(array_diff_key($saved['items'], $previous['items'])),
            'resonators' => $types[WwCatalog::TYPE_RESONATOR] ?? 0,
            'weapons' => $types[WwCatalog::TYPE_WEAPON] ?? 0,
            'resonator_phases' => count($saved['phases'][WwCatalog::TYPE_RESONATOR]),
            'weapon_phases' => count($saved['phases'][WwCatalog::TYPE_WEAPON]),
            'missing_previews' => $catalog['missing_previews'],
            'unresolved_names' => $catalog['unresolved_names'],
        ];

        $this->logger->info(sprintf(
            'Wuthering Waves catalog updated from nanoka %s and irminsul.gg: %d items (%d new), %d resonator phases, %d weapon phases.',
            $result['live'],
            $result['items'],
            $result['new_items'],
            $result['resonator_phases'],
            $result['weapon_phases'],
        ));
        $this->images->start(WutheringWavesService::GAME_BIZ);

        return $result;
    }
}
