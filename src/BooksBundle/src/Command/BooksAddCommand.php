<?php

namespace App\BooksBundle\Command;

use App\BooksBundle\Repository\LibraryRepository;
use App\BooksBundle\Service\BookAdder;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Adds the files that "Add books" queued for a library (BookAdder): the operations_async worker runs it.
 */
#[AsCommand(name: 'books:add', description: 'Add the files that are queued for a library of books')]
class BooksAddCommand extends Command
{
    use BookWorkReportTrait;

    public function __construct(
        private readonly LibraryRepository $libraryRepository,
        private readonly BookAdder         $adder,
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

        return $this->report($io, $this->adder->run($entity));
    }
}
