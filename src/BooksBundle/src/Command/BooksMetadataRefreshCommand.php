<?php

namespace App\BooksBundle\Command;

use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\LibraryRepository;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\MetadataRefresher;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Does the refresh of the metadata that "Refresh metadata" queued for a library (MetadataRefresher): the operations_async
 * worker runs it.
 *
 * By hand, --dry-run shows what a refresh would change in the books of every library, or in one of them, and writes
 * nothing.
 */
#[AsCommand(name: 'books:metadata:refresh', description: 'Do the refresh of the metadata that is queued for a library of books, or show what one would change')]
class BooksMetadataRefreshCommand extends Command
{
    use BookWorkReportTrait;

    private const int MAX_VALUE_LENGTH = 70;

    public function __construct(
        private readonly LibraryRepository   $libraryRepository,
        private readonly BookRepository      $bookRepository,
        private readonly MetadataRefresher   $refresher,
        private readonly BookMetadataUpdater $metadataUpdater,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The id of the library whose queued refresh is done')]
        ?int $library = null,
        #[Option('Show what a refresh would change, without writing anything')]
        bool $dryRun = false,
        #[Option('With --dry-run, only the book with this id')]
        ?int $book = null,
    ): int {
        if ($dryRun === ($library !== null) || ($book !== null && !$dryRun)) {
            $io->error('Give the id of a library to do the refresh that is queued for it, or --dry-run (with --book for one book) to see what a refresh would change.');

            return Command::INVALID;
        }
        if ($dryRun) {
            return $this->preview($io, $book);
        }

        $entity = $this->libraryRepository->find($library);
        if ($entity === null) {
            $io->error(sprintf('Library %d not found.', $library));

            return Command::FAILURE;
        }

        return $this->report($io, $this->refresher->run($entity));
    }

    private function preview(SymfonyStyle $io, ?int $book): int
    {
        if ($book !== null) {
            $found = $this->bookRepository->find($book);
            if ($found === null) {
                $io->error(sprintf('Book %d not found.', $book));

                return Command::FAILURE;
            }
            $books = [$found];
        } else {
            $books = $this->bookRepository->findBy([], ['id' => 'ASC']);
        }

        $changed = 0;
        $errors = [];
        foreach ($books as $item) {
            try {
                $changes = $this->metadataUpdater->preview($item);
            } catch (InvalidBookPathException|BookFileNotFoundException|EpubReadException $e) {
                // A bad file does not stop the others
                $errors[] = [$item->getId(), $item->getUrl(), $e->getMessage()];
                continue;
            }
            if ($changes === []) {
                continue;
            }
            ++$changed;
            $io->section(sprintf('#%d %s', $item->getId(), $item->getUrl()));
            $io->table(['Field', 'Before', 'After'], array_map(
                static fn (string $field, array $change): array => [$field, self::shorten($change['old']), self::shorten($change['new'])],
                array_keys($changes),
                $changes,
            ));
        }

        if ($errors !== []) {
            $io->warning(sprintf('%d book(s) could not be read:', count($errors)));
            $io->table(['Book', 'Path', 'Error'], $errors);
        }
        $summary = sprintf('%d book(s) read, %d would change (nothing is written), %d unchanged, %d error(s).',
            count($books),
            $changed,
            count($books) - $changed - count($errors),
            count($errors),
        );
        $errors === [] ? $io->success($summary) : $io->note($summary);

        return $errors === [] ? Command::SUCCESS : Command::FAILURE;
    }

    private static function shorten(?string $value): string
    {
        if ($value === null) {
            return '—';
        }

        return mb_strlen($value) > self::MAX_VALUE_LENGTH ? mb_substr($value, 0, self::MAX_VALUE_LENGTH - 1) . '…' : $value;
    }
}
