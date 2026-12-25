<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\CoreBundle\Service\Mercure\QuickHub;
use App\BooksBundle\Model\Channel;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Tells the open library pages that a book was added, re-read or removed (private Mercure updates on the topics of
 * Model\Channel): "All books" of its library, plus its shelf or "Not in shelves". A book in no library is on no page.
 *
 * Called after the change is saved: a hub that is down or slow (QuickHub gives up after a few seconds) is logged and
 * never fails the request or the command, whose change is already in the database.
 */
class BookUpdatePublisher
{
    public const string ADD = 'book:add';
    public const string RECREATE = 'book:recreate';
    public const string REMOVE = 'book:remove';

    public function __construct(
        // Short timeouts: a hub that hangs must not hold the request (see the CoreBundle Mercure README)
        #[Autowire(service: QuickHub::class)]
        private readonly HubInterface        $hub,
        private readonly NormalizerInterface $normalizer,
        private readonly ?LoggerInterface    $logger = null,
    ) {
    }

    /**
     * @param int|null $bookId the id for a removed book, which the entity no longer has after the flush
     */
    public function publish(Book $book, string $action, ?int $bookId = null): void
    {
        $libraryId = $book->getLibraryId();
        if ($libraryId === null) {
            return;
        }
        $data = $action === self::REMOVE
            ? ['id' => $bookId ?? $book->getId()]
            : $this->normalizer->normalize($book, null, [
                BookMetadataNormalizer::FILTER_TYPE => BookMetadataNormalizer::FILTER_THUMB,
                'groups' => ['book:list'],
            ]);

        try {
            $this->hub->publish(new Update(
                [
                    $book->getShelfId()
                        ? sprintf(Channel::LIBRARY_SHELVES_ID, $libraryId, $book->getShelfId())
                        : sprintf(Channel::LIBRARY_NOT_IN_SHELVES, $libraryId),
                    sprintf(Channel::LIBRARY_ALL, $libraryId),
                ],
                json_encode(['action' => $action, 'book' => $data], JSON_THROW_ON_ERROR),
                true,
            ));
        } catch (\Throwable $e) {
            $this->logger?->warning('The Mercure update {action} of book #{book} could not be published: {error}', [
                'action' => $action,
                'book' => $bookId ?? $book->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
