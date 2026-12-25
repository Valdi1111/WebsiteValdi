<?php

namespace App\BooksBundle\Normalizer;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Model\BookFileStatus;
use App\BooksBundle\Repository\BookEditSessionRepository;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Adds `edit_dirty` to the books of the lists (group book:list): whether the book is open in the EPUB editor with
 * changes not saved into its file yet. The library cards show "unsaved changes" from it.
 *
 * The ids of those books are read once per request (BookEditSessionRepository::findDirtyBookIds(), a handful of
 * rows at most), so a list of hundreds of books costs one query, not one per book.
 *
 * It also adds `file_status` when the caller gives it in the context (FILE_STATUS): only the routes of a single book
 * do, since it looks at the disk.
 */
class BookNormalizer implements NormalizerInterface, ResetInterface
{
    public const string LIST_GROUP = 'book:list';

    /** Context key: the BookFileStatus of the book */
    public const string FILE_STATUS = 'book_file_status';

    /** @var array<int, true>|null */
    private ?array $dirtyIds = null;

    public function __construct(
        #[Autowire(service: 'serializer.normalizer.object')]
        private readonly NormalizerInterface       $normalizer,
        private readonly BookEditSessionRepository $sessions,
    ) {
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        if (!$data instanceof Book) {
            throw new InvalidArgumentException(sprintf("The object must be an instance of '%s'.", Book::class));
        }
        $fileStatus = $context[self::FILE_STATUS] ?? null;
        unset($context[self::FILE_STATUS]);
        $json = $this->normalizer->normalize($data, $format, $context);
        if (in_array(self::LIST_GROUP, (array) ($context['groups'] ?? []), true)) {
            $this->dirtyIds ??= array_fill_keys($this->sessions->findDirtyBookIds(), true);
            $json['edit_dirty'] = isset($this->dirtyIds[$data->getId()]);
        }
        if ($fileStatus instanceof BookFileStatus) {
            $json['file_status'] = $fileStatus->value;
        }

        return $json;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof Book;
    }

    public function getSupportedTypes(?string $format): array
    {
        return [
            Book::class => true,
        ];
    }

    /**
     * Forgets the ids read: the next list reads them again (a long-running process, or after a change).
     */
    public function reset(): void
    {
        $this->dirtyIds = null;
    }
}
