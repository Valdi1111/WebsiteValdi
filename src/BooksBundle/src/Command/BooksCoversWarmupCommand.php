<?php

namespace App\BooksBundle\Command;

use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\CoverWarmup;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Service\FilterService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs CoverWarmup, for a minute at most: the operations_async worker does it, and by hand it says how far the covers are.
 *
 * With an option it generates the cached cover images (LiipImagine) of every book whose metadata declare a cover, or of
 * one book, until the end and out of the panel. Images already cached are left alone unless --force. The images are
 * written by whoever runs the command: README §4.8 says who can.
 */
#[AsCommand(name: 'books:covers:warmup', description: 'Generate the cached cover images of the books that have a cover')]
class BooksCoversWarmupCommand extends Command
{
    /** The books the cover loader finds are let go after this many, so that a long run keeps a flat memory */
    public const int CLEAR_EVERY = 50;

    public function __construct(
        private readonly BookRepository         $bookRepository,
        private readonly FilterService          $filterService,
        private readonly EntityManagerInterface $entityManager,
        private readonly CoverWarmup            $warmup,
    ) {
        parent::__construct();
    }

    /**
     * @param list<string> $filter
     */
    public function __invoke(
        SymfonyStyle $io,
        #[Option('Only this filter: books_thumb (the cards) or books_cover (the detail); both when omitted', suggestedValues: BookMetadataNormalizer::FILTERS)]
        array $filter = [],
        #[Option('Only the book with this id')]
        ?int $book = null,
        #[Option('Generate the images again, also the ones already cached')]
        bool $force = false,
    ): int {
        if ($filter === [] && $book === null && !$force) {
            return $this->warmUp($io);
        }

        $filters = $filter === [] ? BookMetadataNormalizer::FILTERS : array_values(array_unique($filter));
        $unknown = array_diff($filters, BookMetadataNormalizer::FILTERS);
        if ($unknown !== []) {
            $io->error(sprintf('Unknown filter "%s": use %s.', implode('", "', $unknown), implode(' or ', BookMetadataNormalizer::FILTERS)));

            return Command::INVALID;
        }

        if ($book !== null) {
            $found = $this->bookRepository->find($book);
            if ($found === null) {
                $io->error(sprintf('Book %d not found.', $book));

                return Command::FAILURE;
            }
            if (!$found->getBookMetadata()?->hasCover()) {
                $io->error(sprintf('Book %d has no cover.', $book));

                return Command::FAILURE;
            }
            $ids = [$book];
        } else {
            $ids = $this->bookRepository->findIdsWithCover();
        }

        $generated = 0;
        $cached = 0;
        $errors = [];
        $progress = $io->createProgressBar(count($ids) * count($filters));
        foreach ($ids as $index => $id) {
            foreach ($filters as $name) {
                try {
                    if ($this->filterService->warmUpCache((string) $id, $name, null, $force)) {
                        ++$generated;
                    } else {
                        ++$cached;
                    }
                } catch (\Exception $e) {
                    // A cover that cannot be read, resized or written does not stop the others
                    $errors[] = [$id, $name, $e->getMessage()];
                }
                $progress->advance();
            }
            if (($index + 1) % self::CLEAR_EVERY === 0) {
                $this->entityManager->clear();
            }
        }
        $progress->finish();
        $io->newLine(2);

        if ($errors !== []) {
            $io->warning(sprintf('%d image(s) could not be generated:', count($errors)));
            $io->table(['Book', 'Filter', 'Error'], $errors);
        }
        $summary = sprintf('%d book(s), filter(s) %s: %d image(s) generated, %d already cached, %d error(s).',
            count($ids),
            implode(', ', $filters),
            $generated,
            $cached,
            count($errors),
        );
        $errors === [] ? $io->success($summary) : $io->note($summary);

        return $errors === [] ? Command::SUCCESS : Command::FAILURE;
    }

    private function warmUp(SymfonyStyle $io): int
    {
        $run = $this->warmup->run();

        if ($run['errors'] !== []) {
            $io->table(['Book', 'Path', 'Error'], array_map(static fn (array $error): array => [$error['id'], $error['path'], $error['error']], $run['errors']));
        }
        if ($run['status'] === 'queued') {
            $io->note(sprintf('%d image(s) left for the next run, which is queued.', $run['total'] - $run['processed']));
        }
        $io->success(sprintf('%d of %d missing image(s) done, %d error(s).', $run['processed'], $run['total'], count($run['errors'])));

        return Command::SUCCESS;
    }
}
