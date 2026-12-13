<?php

namespace App\BooksBundle\Command;

use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\BookRepository;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Service\FilterService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Generates the cached cover images (LiipImagine) of every book whose metadata declare a cover, or of one book, so
 * that the library pages do not generate them on their first view. Images already cached are left alone unless
 * --force. The images are written by whoever runs the command: run it as the PHP-FPM user.
 */
#[AsCommand(name: 'books:covers:warmup', description: 'Generate the cached cover images of the books that have a cover')]
class BooksCoversWarmupCommand extends Command
{
    /** The filters of the covers: the cards, then the detail */
    public const array FILTERS = [BookMetadataNormalizer::FILTER_THUMB, BookMetadataNormalizer::FILTER_COVER];

    /** The books the cover loader finds are let go after this many, so that a long run keeps a flat memory */
    public const int CLEAR_EVERY = 50;

    public function __construct(
        private readonly BookRepository         $bookRepository,
        private readonly FilterService          $filterService,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    /**
     * @param list<string> $filter
     */
    public function __invoke(
        SymfonyStyle $io,
        #[Option('Only this filter: books_thumb (the cards) or books_cover (the detail); both when omitted', suggestedValues: self::FILTERS)]
        array $filter = [],
        #[Option('Only the book with this id')]
        ?int $book = null,
        #[Option('Generate the images again, also the ones already cached')]
        bool $force = false,
    ): int {
        $filters = $filter === [] ? self::FILTERS : array_values(array_unique($filter));
        $unknown = array_diff($filters, self::FILTERS);
        if ($unknown !== []) {
            $io->error(sprintf('Unknown filter "%s": use %s.', implode('", "', $unknown), implode(' or ', self::FILTERS)));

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
}
