<?php

namespace App\AnimeBundle\Command;

use App\AnimeBundle\Exception\CacheRefreshException;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\AnimeTrackerLocator;
use App\AnimeBundle\Service\Tracker\ListRefreshProgress;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * Reads the lists of the trackers again, one after the other: one that fails does not stop the next one. How each one goes
 * is in the panel of the operations (ListRefreshProgress).
 */
#[AsCronTask('@midnight', arguments: ['--tracker' => self::MAIN_TRACKER], transports: 'operations_async')]
#[AsCommand(name: 'anime:cache-refresh', description: 'Anime tracking cache refresh')]
class AnimeCacheRefreshCommand extends Command
{
    /** Value of --tracker: the main tracker of the Settings page */
    public const string MAIN_TRACKER = 'main';

    public function __construct(
        private readonly AnimeTrackerLocator $trackerLocator,
        private readonly AnimeSettings       $settings,
        private readonly ListRefreshProgress $progress,
        private readonly ManagerRegistry     $managerRegistry,
        #[Target('anime.cache')]
        private readonly LoggerInterface     $logger,
        ?string                              $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->addOption('tracker', 't', InputOption::VALUE_OPTIONAL, 'Target tracker (myanimelist, anilist, main for the main tracker of the Settings page, or all)', 'all');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $trackerOption = $input->getOption('tracker');

        if ($trackerOption === self::MAIN_TRACKER) {
            $trackerOption = $this->settings->mainTracker();
        }

        $trackersToRefresh = $trackerOption === 'all'
            ? $this->trackerLocator
            : [$trackerOption => $this->trackerLocator->get($trackerOption)];

        $exitCode = Command::SUCCESS;
        foreach ($trackersToRefresh as $name => $tracker) {
            $output->writeln(sprintf("Refreshing anime cache for tracker [%s]...", strtoupper($name)));
            $progress = $this->progress->of($name);
            // Before the user name is read: ListRefreshStarter counts on it
            $refresh = $progress->start();
            try {
                $count = count($tracker->refreshAnimeCache());
            } catch (\Throwable $e) {
                $this->logger->error('The list of {tracker} could not be refreshed.', ['tracker' => $name, 'exception' => $e]);
                $error = $e instanceof CacheRefreshException ? $e->getMessage() : 'The list could not be saved: the reason is in the log.';
                $progress->save(['status' => 'failed', 'error' => $error] + $refresh);
                $output->writeln(sprintf('[%s] %s', strtoupper($name), OutputFormatter::escape($error)));
                $exitCode = Command::FAILURE;
                // A failed save closes the entity manager, which is the one of the next tracker too
                $this->managerRegistry->resetManager();
                continue;
            }
            $progress->save(['status' => 'completed', 'processed' => $count] + $refresh);
            $output->writeln(sprintf("[%s] anime cache refreshed successfully!", strtoupper($name)));
        }

        $output->writeln("");
        return $exitCode;
    }
}
