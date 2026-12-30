<?php

namespace App\BooksBundle\Command;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\CoverWarmup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reads the metadata and the cover of every registered book (or one) from its file again, as "Recreate" does, and
 * prints what changed. With --dry-run nothing is written: run it first to see the differences.
 */
#[AsCommand(name: 'books:metadata:refresh', description: 'Read the metadata and the cover of the books again from their files')]
class BooksMetadataRefreshCommand extends Command
{
    private const int BATCH_SIZE = 50;
    private const int MAX_VALUE_LENGTH = 70;

    public function __construct(
        private readonly BookRepository         $bookRepository,
        private readonly BookMetadataUpdater    $metadataUpdater,
        private readonly BookUpdatePublisher    $publisher,
        private readonly CoverWarmup            $covers,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Only the book with this id')]
        ?int $book = null,
        #[Option('Show what would change, without writing anything')]
        bool $dryRun = false,
    ): int {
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

        $changed = [];
        $errors = [];
        $pending = [];
        foreach ($books as $item) {
            try {
                $changes = $dryRun ? $this->metadataUpdater->preview($item) : $this->metadataUpdater->update($item);
            } catch (InvalidBookPathException|BookFileNotFoundException|EpubReadException $e) {
                // A bad file does not stop the others
                $errors[] = [$item->getId(), $item->getUrl(), $e->getMessage()];
                continue;
            }
            if ($changes === []) {
                continue;
            }
            $changed[] = $item;
            $io->section(sprintf('#%d %s', $item->getId(), $item->getUrl()));
            $io->table(['Field', 'Before', 'After'], array_map(
                static fn (string $field, array $change): array => [$field, self::shorten($change['old']), self::shorten($change['new'])],
                array_keys($changes),
                $changes,
            ));
            if (!$dryRun) {
                $pending[] = $item;
                if (count($pending) >= self::BATCH_SIZE) {
                    $this->flush($pending);
                    $pending = [];
                }
            }
        }
        if (!$dryRun) {
            $this->flush($pending);
            $this->covers->start(...$changed);
        }

        if ($errors !== []) {
            $io->warning(sprintf('%d book(s) could not be read:', count($errors)));
            $io->table(['Book', 'Path', 'Error'], $errors);
        }
        $summary = sprintf('%d book(s) read, %d %s, %d unchanged, %d error(s).',
            count($books),
            count($changed),
            $dryRun ? 'would change (dry run: nothing written)' : 'changed',
            count($books) - count($changed) - count($errors),
            count($errors),
        );
        $errors === [] ? $io->success($summary) : $io->note($summary);

        return $errors === [] ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Writes a batch and tells the open library pages.
     *
     * @param list<Book> $books
     */
    private function flush(array $books): void
    {
        if ($books === []) {
            return;
        }
        $this->entityManager->flush();
        foreach ($books as $book) {
            $this->publisher->publish($book, BookUpdatePublisher::RECREATE);
        }
    }

    private static function shorten(?string $value): string
    {
        if ($value === null) {
            return '—';
        }

        return mb_strlen($value) > self::MAX_VALUE_LENGTH ? mb_substr($value, 0, self::MAX_VALUE_LENGTH - 1) . '…' : $value;
    }
}
