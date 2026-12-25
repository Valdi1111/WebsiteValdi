<?php

namespace App\Tests\BooksBundle\Normalizer;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Model\BookFileStatus;
use App\BooksBundle\Normalizer\BookNormalizer;
use App\BooksBundle\Repository\BookEditSessionRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * `edit_dirty` on the books of the lists: true for the books open in the editor with changes to save, added only
 * in the book:list group, and read with one query for a whole list (again after reset()). `file_status` on a single
 * book, when the controller gives it.
 */
class BookNormalizerTest extends TestCase
{
    private int $lookups = 0;

    /** @var array<string, mixed> context given to the inner normalizer */
    private array $innerContext = [];

    public function testListBooksTellWhetherTheyHaveUnsavedEditorChanges(): void
    {
        $normalizer = $this->normalizer([7]);

        $this->assertSame(['id' => 7, 'edit_dirty' => true], $normalizer->normalize(self::book(7), null, ['groups' => ['book:list']]));
        $this->assertSame(['id' => 8, 'edit_dirty' => false], $normalizer->normalize(self::book(8), null, ['groups' => 'book:list']));
        $this->assertSame(1, $this->lookups, 'one query for the whole list');
    }

    public function testOtherGroupsDoNotGetTheFlag(): void
    {
        $normalizer = $this->normalizer([7]);

        $this->assertSame(['id' => 7], $normalizer->normalize(self::book(7), null, ['groups' => ['book:metadata']]));
        $this->assertSame(0, $this->lookups);
    }

    public function testTheFileStatusOfTheContextIsAdded(): void
    {
        $json = $this->normalizer([])->normalize(self::book(7), null, ['groups' => ['book:metadata'], BookNormalizer::FILE_STATUS => BookFileStatus::LibraryUnavailable]);

        $this->assertSame(['id' => 7, 'file_status' => 'library_unavailable'], $json);
        $this->assertArrayNotHasKey(BookNormalizer::FILE_STATUS, $this->innerContext, 'Not for the books nested in this one');
    }

    public function testResetReadsTheIdsAgain(): void
    {
        $normalizer = $this->normalizer([7]);
        $normalizer->normalize(self::book(7), null, ['groups' => ['book:list']]);

        $normalizer->reset();
        $normalizer->normalize(self::book(7), null, ['groups' => ['book:list']]);

        $this->assertSame(2, $this->lookups);
        $this->assertTrue($normalizer->supportsNormalization(self::book(7)));
        $this->assertFalse($normalizer->supportsNormalization(new \stdClass()));
    }

    /**
     * @param list<int> $dirtyIds
     */
    private function normalizer(array $dirtyIds): BookNormalizer
    {
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturnCallback(function (Book $book, ?string $format = null, array $context = []): array {
            $this->innerContext = $context;

            return ['id' => $book->getId()];
        });
        $sessions = $this->createStub(BookEditSessionRepository::class);
        $sessions->method('findDirtyBookIds')->willReturnCallback(function () use ($dirtyIds): array {
            ++$this->lookups;

            return $dirtyIds;
        });

        return new BookNormalizer($inner, $sessions);
    }

    private static function book(int $id): Book
    {
        $book = new Book();
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, $id);

        return $book;
    }
}
