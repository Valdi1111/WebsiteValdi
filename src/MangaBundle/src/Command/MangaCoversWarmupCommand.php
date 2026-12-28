<?php

namespace App\MangaBundle\Command;

use App\MangaBundle\Service\CoverWarmup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs CoverWarmup, for a minute at most. By hand it says how far the covers are.
 */
#[AsCommand(name: 'manga:covers:warmup', description: 'Make the covers of the volumes and the chapters that are not there yet')]
class MangaCoversWarmupCommand extends Command
{
    public function __construct(private readonly CoverWarmup $warmup)
    {
        parent::__construct();
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $run = $this->warmup->run();

        if ($run['errors'] !== []) {
            $io->table(['Series', 'Part', 'Error'], array_map(static fn (array $error): array => [$error['series'], $error['part'], $error['error']], $run['errors']));
        }
        if ($run['status'] === 'queued') {
            $io->note(sprintf('%d cover(s) left for the next run, which is queued.', $run['total'] - $run['processed']));
        }
        $io->success(sprintf('%d of %d missing cover(s) done, %d error(s).', $run['processed'], $run['total'], count($run['errors'])));

        return Command::SUCCESS;
    }
}
