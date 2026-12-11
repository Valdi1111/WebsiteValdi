<?php

namespace App\AnimeBundle\Command;

use App\AnimeBundle\Service\Reorganization\SeasonFolderReorganizer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'anime:season-folders:recover', description: 'Complete or undo a season folder operation left half done')]
class AnimeSeasonFoldersRecoverCommand extends Command
{
    public function __construct(
        private readonly SeasonFolderReorganizer $reorganizer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('abandon', null, InputOption::VALUE_REQUIRED, 'Give up the pending operation after checking its files by hand (the reason is recorded): use it only when the recovery reports problems it cannot solve');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $reason = $input->getOption('abandon');
        if ($reason !== null) {
            $operation = $this->reorganizer->abandonPending((string) $reason);
            if ($operation === null) {
                $io->success('No season folder operation is pending.');
                return Command::SUCCESS;
            }
            $io->warning(sprintf('Operation #%d abandoned: the library is unblocked. Check its files: %s', $operation->getId(), $operation->getError()));
            return Command::SUCCESS;
        }

        $result = $this->reorganizer->recoverPending(wait: true);
        if ($result === null) {
            $io->success('No season folder operation is pending.');
            return Command::SUCCESS;
        }

        [$operation, $problems] = $result;
        if ($problems === []) {
            $io->success(sprintf('Operation #%d: %s.', $operation->getId(), $operation->getState()->value));
            return Command::SUCCESS;
        }

        $io->error(sprintf('Operation #%d is still pending:', $operation->getId()));
        $io->listing($problems);

        return Command::FAILURE;
    }
}
