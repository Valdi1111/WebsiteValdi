<?php

namespace App\KurogamesBundle\Command;

use App\KurogamesBundle\Service\Catalog\WwCatalogUpdater;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Manual catalog update; the weekly update runs as the "catalog_update" task of the kurogames schedule.
 *
 * A rebuild that loses more than WwCatalogUpdater::MAX_PHASE_DECREASE phases of a list is refused as a truncated
 * source, here and in the scheduled task: --force accepts it once the source has been checked.
 */
#[AsCommand(name: 'kurogames:ww-catalog:update', description: 'Rebuild the Wuthering Waves resonator, weapon and banner catalog from nanoka and irminsul.gg')]
class WwCatalogUpdateCommand extends Command
{
    public function __construct(
        private readonly WwCatalogUpdater $updater,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Save the rebuilt catalog even when it has far fewer banner phases than the stored one')]
        bool $force = false,
    ): int {
        try {
            $result = $this->updater->update($force);
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->title('Wuthering Waves catalog updated');
        $io->definitionList(
            ['Built at' => $result['built_at']],
            ['Data versions' => sprintf('%s (live), %s (latest)', $result['live'], $result['latest'])],
            ['Items' => sprintf('%d (%d new)', $result['items'], $result['new_items'])],
            ['Resonators' => (string) $result['resonators']],
            ['Weapons' => (string) $result['weapons']],
            ['Resonator phases' => (string) $result['resonator_phases']],
            ['Weapon phases' => (string) $result['weapon_phases']],
        );
        if ($result['missing_previews'] > 0) {
            $io->warning(sprintf('%d resonator splash arts could not be read (see the kurogames-wuthering-waves log).', $result['missing_previews']));
        }
        if ($result['unresolved_names'] > 0) {
            $io->warning(sprintf('%d rate-up names match no item (see the kurogames-wuthering-waves log).', $result['unresolved_names']));
        }
        $io->success('Catalog saved.');

        return Command::SUCCESS;
    }
}
