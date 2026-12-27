<?php

namespace App\MangaBundle\Command;

use App\MangaBundle\Service\ListLinker;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\MangaScanner;
use App\MangaBundle\Service\ScanProgress;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * Looks for new, changed and deleted series and parts in the manga folder (MangaScanner), every night. "Scan" in the
 * site runs it too.
 */
#[AsCronTask('0 5 * * *', transports: 'core_async')]
#[AsCommand(name: 'manga:scan', description: 'Look for new, changed and deleted series, volumes and chapters in the manga folder')]
class MangaScanCommand extends Command
{
    public function __construct(
        private readonly MangaFolder  $folder,
        private readonly MangaScanner $scanner,
        private readonly ScanProgress $progress,
        private readonly ListLinker   $linker,
    ) {
        parent::__construct();
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if (!$this->folder->isConfigured()) {
            // Not a failure: the task runs every night, also on a server without manga
            $io->note('The manga folder is not configured (MANGA_BASE_FOLDER is empty).');
            $scan = $this->progress->get();
            if (($scan['status'] ?? null) === 'queued') {
                // The site queues a scan only with the folder: this worker started before the setting
                $this->progress->save(['status' => 'failed', 'error' => 'The worker does not know the manga folder yet (MANGA_BASE_FOLDER). Restart the workers.'] + $scan);
            }

            return Command::SUCCESS;
        }

        $scan = $this->scanner->scan();
        if ($scan['errors'] !== []) {
            $io->table(['Series', 'Part', 'Error'], array_map(array_values(...), $scan['errors']));
        }
        if ($scan['status'] === 'failed') {
            $io->error($scan['error']);

            return Command::FAILURE;
        }
        // The new series may be in the list of the trackers
        $this->linker->link();
        $io->success(sprintf(
            '%d series: %d part(s) added, %d updated, %d missing, %d error(s).',
            $scan['processed'],
            $scan['added'],
            $scan['updated'],
            $scan['missing'],
            count($scan['errors']),
        ));

        return Command::SUCCESS;
    }
}
