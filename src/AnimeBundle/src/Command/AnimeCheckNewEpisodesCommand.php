<?php

namespace App\AnimeBundle\Command;

use App\AnimeBundle\Service\EpisodeDownloadManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

#[AsCronTask('*/5 * * * *', transports: 'operations_async')]
#[AsCommand(name: 'anime:check-new-episodes', description: 'Check the main provider for new episodes')]
class AnimeCheckNewEpisodesCommand extends Command
{
    public function __construct(
        private readonly EpisodeDownloadManager $downloadManager,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $results = $this->downloadManager->checkNewEpisodes();
            $queued = array_filter($results, static fn($result) => $result->getOutcome()->isQueued());
            $io->success(sprintf('Handled %d episodes, %d queued.', count($results), count($queued)));
        } catch (\Throwable $e) {
            $io->warning('Check skipped or partially failed: ' . $e->getMessage());
            return Command::SUCCESS;
        }

        return Command::SUCCESS;
    }
}
