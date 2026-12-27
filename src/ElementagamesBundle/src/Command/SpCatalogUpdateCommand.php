<?php

namespace App\ElementagamesBundle\Command;

use App\ElementagamesBundle\Service\Catalog\SpCatalogUpdater;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Manual catalog update; the daily update runs as the "catalog_update" task of the elementagames schedule.
 */
#[AsCommand(name: 'elementagames:sp-catalog:update', description: 'Rebuild the Silver Palace character and Motive catalog from sp.everness.info')]
class SpCatalogUpdateCommand extends Command
{
    public function __construct(
        private readonly SpCatalogUpdater $updater,
    ) {
        parent::__construct();
    }

    public function __invoke(SymfonyStyle $io): int
    {
        try {
            $result = $this->updater->update();
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->title('Silver Palace catalog updated');
        $io->definitionList(
            ['Built at' => $result['built_at']],
            ['Items' => sprintf('%d (%d new)', $result['items'], $result['new_items'])],
            ['Characters' => (string) $result['characters']],
            ['Motives' => (string) $result['motives']],
        );
        $io->success('Catalog saved.');

        return Command::SUCCESS;
    }
}
