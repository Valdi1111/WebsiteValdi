<?php

namespace App\MangaBundle\Command;

use App\MangaBundle\Repository\LibraryRepository;
use App\MangaBundle\Service\MetadataRefresher;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Does the refresh of the metadata that the site queued for a library (MetadataRefresher): after "Refresh metadata", and
 * after a scan for the new series.
 */
#[AsCommand(name: 'manga:metadata:refresh', description: 'Do the refresh of the metadata that is queued for a manga library')]
class MetadataRefreshCommand extends Command
{
    public function __construct(
        private readonly LibraryRepository $libraryRepository,
        private readonly MetadataRefresher $refresher,
    ) {
        parent::__construct();
    }

    public static function queue(MessageBusInterface $bus, int $library): void
    {
        // Not tried again by the queue: a failed refresh is shown by the page, and the button starts a new one
        $bus->dispatch(new RunCommandMessage("manga:metadata:refresh $library", throwOnFailure: false), [new TransportNamesStamp('library_async')]);
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The id of the library')]
        int $library,
    ): int {
        $entity = $this->libraryRepository->find($library);
        if ($entity === null) {
            $io->error(sprintf('Library %d not found.', $library));

            return Command::FAILURE;
        }
        $run = $this->refresher->run($entity);
        if ($run === null) {
            $io->note('Nothing is queued: a refresh is started from the site.');

            return Command::SUCCESS;
        }

        if ($run['errors'] !== []) {
            $io->table(['Series', 'Part', 'Error'], array_map(array_values(...), $run['errors']));
        }
        $summary = sprintf('%d of %d done, %d not matched, %d error(s).', $run['processed'], $run['total'], count($run['unmatched']), count($run['errors']));
        if ($run['status'] === 'failed') {
            $io->error([$run['error'], $summary]);

            return Command::FAILURE;
        }
        $io->success($summary);

        return Command::SUCCESS;
    }
}
