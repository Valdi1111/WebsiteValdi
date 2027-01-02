<?php

namespace App\BooksBundle\Command;

use App\BooksBundle\Repository\LibraryRepository;
use App\BooksBundle\Service\Metadata\ShelfMetadataRefresher;
use App\BooksBundle\Service\Release\ReleaseChecker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * Looks for new volumes of the series of the shelves (ReleaseChecker), every night for every library. "Check new
 * volumes" in the shelves index runs it for one library. After it the shelves that were never looked for on MangaBaka are
 * queued (ShelfMetadataRefresher).
 */
#[AsCronTask('30 4 * * *', transports: 'operations_async')]
#[AsCommand(name: 'books:releases:check', description: 'Look for new volumes of the series of the shelves')]
class BooksReleasesCheckCommand extends Command
{
    public function __construct(
        private readonly LibraryRepository      $libraryRepository,
        private readonly ReleaseChecker         $checker,
        private readonly ShelfMetadataRefresher $refresher,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Only the library with this id')]
        ?int $library = null,
    ): int {
        $libraries = $library === null ? $this->libraryRepository->findBy([], ['name' => 'ASC']) : array_filter([$this->libraryRepository->find($library)]);
        if ($library !== null && $libraries === []) {
            $io->error(sprintf('Library %d not found.', $library));

            return Command::FAILURE;
        }

        foreach ($libraries as $item) {
            $check = $this->checker->check($item);
            $io->section($item->getName());
            foreach (['unlinked' => 'Without a series on RanobeDB (set it in "Edit shelf")', 'errors' => 'RanobeDB answered with an error'] as $list => $label) {
                if ($check[$list] !== []) {
                    $io->text($label . ':');
                    $io->listing(array_column($check[$list], 'name'));
                }
            }
            $summary = sprintf('%d of %d shelves checked, %d without a series, %d error(s).', $check['processed'], $check['total'], count($check['unlinked']), count($check['errors']));
            if ($check['status'] === 'failed') {
                // The other libraries would fail too
                $io->error([$check['error'], $summary]);

                return Command::FAILURE;
            }
            $io->success($summary);
            $this->refresher->startNew($item);
        }

        return Command::SUCCESS;
    }
}
