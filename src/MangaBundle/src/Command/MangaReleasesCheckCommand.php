<?php

namespace App\MangaBundle\Command;

use App\MangaBundle\Service\Release\ReleaseChecker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * Looks for new volumes of the series of every library (ReleaseChecker): every night, after the scan, and with
 * "Check new volumes" in a library.
 */
#[AsCronTask('30 5 * * *', transports: 'core_async')]
#[AsCommand(name: 'manga:releases:check', description: 'Look for new volumes of the series of the manga libraries')]
class MangaReleasesCheckCommand extends Command
{
    public function __construct(private readonly ReleaseChecker $checker)
    {
        parent::__construct();
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $check = $this->checker->check();
        foreach (['unlinked' => 'Not linked to an entry of the list (set it in "Edit link")', 'errors' => 'MangaBaka answered with an error'] as $list => $label) {
            if ($check[$list] !== []) {
                $io->text($label . ':');
                $io->listing(array_column($check[$list], 'title'));
            }
        }
        $summary = sprintf('%d of %d series checked, %d without an entry, %d error(s).', $check['processed'], $check['total'], count($check['unlinked']), count($check['errors']));
        if ($check['status'] === 'failed') {
            $io->error([$check['error'], $summary]);

            return Command::FAILURE;
        }
        $io->success($summary);

        return Command::SUCCESS;
    }
}
