<?php

namespace App\MangaBundle\Command;

use App\MangaBundle\Repository\LibraryRepository;
use App\MangaBundle\Service\MangaScanner;
use App\MangaBundle\Service\MetadataRefreshStarter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * Looks for new, changed and deleted series and parts in the folder of each library (MangaScanner), every night. "Scan"
 * in the site runs it for one library, and so does a library that was just added. Then the new series are matched with
 * the ones of MangaBaka, and the covers are made.
 */
#[AsCronTask('0 5 * * *', transports: 'core_async')]
#[AsCommand(name: 'manga:scan', description: 'Look for new, changed and deleted series, volumes and chapters in the manga libraries')]
class MangaScanCommand extends Command
{
    public function __construct(
        private readonly LibraryRepository      $libraryRepository,
        private readonly MangaScanner           $scanner,
        private readonly MetadataRefreshStarter $metadata,
        private readonly MessageBusInterface    $bus,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Only the library with this id')]
        ?int $library = null,
    ): int {
        if ($library === null) {
            $libraries = $this->libraryRepository->findBy([], ['name' => \SortDirection::Ascending]);
            if ($libraries === []) {
                // Not a failure: the task runs every night, also on a server without manga
                $io->note('There are no libraries: an admin adds one from the site.');

                return Command::SUCCESS;
            }
        } else {
            $libraries = array_filter([$this->libraryRepository->find($library)]);
            if ($libraries === []) {
                $io->error(sprintf('Library %d not found.', $library));

                return Command::FAILURE;
            }
        }

        $completed = 0;
        foreach ($libraries as $item) {
            $io->section($item->getName());
            $scan = $this->scanner->scan($item);
            if ($scan['errors'] !== []) {
                $io->table(['Series', 'Part', 'Error'], array_map(array_values(...), $scan['errors']));
            }
            if ($scan['status'] === 'failed') {
                $io->error($scan['error']);
                continue;
            }
            ++$completed;
            $this->metadata->startNew($item);
            $io->success(sprintf(
                '%d series: %d part(s) added, %d updated, %d missing, %d error(s).',
                $scan['processed'],
                $scan['added'],
                $scan['updated'],
                $scan['missing'],
                count($scan['errors']),
            ));
        }

        if ($completed > 0) {
            MangaCoversWarmupCommand::queue($this->bus);
        }

        return $completed === count($libraries) ? Command::SUCCESS : Command::FAILURE;
    }
}
