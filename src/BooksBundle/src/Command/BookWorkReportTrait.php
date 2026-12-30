<?php

namespace App\BooksBundle\Command;

use App\BooksBundle\Service\BookWorkProgress;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * What a command that does an operation on a list of books (BookWorkRunner) says at the end.
 *
 * @phpstan-import-type Work from BookWorkProgress
 */
trait BookWorkReportTrait
{
    /**
     * @param Work|null $run
     */
    private function report(SymfonyStyle $io, ?array $run): int
    {
        if ($run === null) {
            $io->note('Nothing is queued: it is started from the site.');

            return Command::SUCCESS;
        }
        if ($run['errors'] !== []) {
            $io->table(['Path', 'Error'], array_map(static fn (array $error): array => [$error['path'], $error['error']], $run['errors']));
        }
        $io->success(sprintf('%d of %d book(s) done, %d error(s).', $run['processed'], $run['total'], count($run['errors'])));

        return Command::SUCCESS;
    }
}
