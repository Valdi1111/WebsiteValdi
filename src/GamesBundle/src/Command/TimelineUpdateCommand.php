<?php

namespace App\GamesBundle\Command;

use App\GamesBundle\Service\Timeline\TimelineUpdater;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The timeline_update tasks of the providers, by hand and in one go: after a deploy, or to see what a source gives.
 */
#[AsCommand(name: 'games:timeline:update', description: 'Read the events and the banners of the games from their sources')]
class TimelineUpdateCommand extends Command
{
    public function __construct(
        private readonly TimelineUpdater $updater,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Only the games of this provider (hoyoverse, gryphline...)')]
        ?string $provider = null,
    ): int {
        try {
            $counts = $this->updater->update($provider);
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        if ($counts === []) {
            $io->error(sprintf('No timeline source for the provider "%s".', $provider));

            return Command::INVALID;
        }

        $io->table(['Game', 'Entries read'], array_map(null, array_keys($counts), array_values($counts)));

        return Command::SUCCESS;
    }
}
