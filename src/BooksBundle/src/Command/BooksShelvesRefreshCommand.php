<?php

namespace App\BooksBundle\Command;

use App\BooksBundle\Repository\LibraryRepository;
use App\BooksBundle\Service\Metadata\ShelfMetadataRefresher;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Does the refresh of the metadata of the shelves that is queued for a library (ShelfMetadataRefresher): the operations_async
 * worker runs it.
 */
#[AsCommand(name: 'books:shelves:refresh', description: 'Do the refresh of the metadata of the shelves that is queued for a library of books')]
class BooksShelvesRefreshCommand extends Command
{
    public function __construct(
        private readonly LibraryRepository      $libraryRepository,
        private readonly ShelfMetadataRefresher $refresher,
    ) {
        parent::__construct();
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
            $io->note('Nothing is queued: it is started from the site, and after the check for new volumes.');

            return Command::SUCCESS;
        }

        if ($run['errors'] !== []) {
            $io->table(['Shelf', 'Error'], array_map(static fn (array $error): array => [$error['path'], $error['error']], $run['errors']));
        }
        $summary = sprintf('%d of %d shelves done, %d not matched, %d error(s).', $run['processed'], $run['total'], count($run['unmatched']), count($run['errors']));
        if ($run['status'] === 'failed') {
            $io->error([$run['error'], $summary]);

            return Command::FAILURE;
        }
        $io->success($summary);

        return Command::SUCCESS;
    }
}
