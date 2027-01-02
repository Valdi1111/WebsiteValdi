<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\CoverProgress;
use App\BooksBundle\Service\CoverWarmup;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Service\FilterService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * When the covers are asked for, which images are made and in which order, how far they are, a book whose cover cannot be
 * made (4 here), and a run that leaves the worker to the others.
 */
class CoverWarmupTest extends TestCase
{
    /** @var array<int, Book> the ones with a cover, by id */
    private array $books = [];

    /** @var list<string> "book filter" of the images that are there */
    private array $stored = [];

    /** @var list<string> "book filter" of the images that were tried */
    private array $tried = [];

    /** @var list<?string> the entry of the .epub that each image was made from */
    private array $entries = [];

    /** @var list<list<int>> the books of each update for the pages */
    private array $told = [];

    /** @var list<string> */
    private array $queued = [];

    /** What happens while the first image is made */
    private ?\Closure $meanwhile = null;

    /** How long an image takes */
    private int $seconds = 0;

    private MockClock $clock;
    private CoverProgress $progress;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
        $this->progress = new CoverProgress(new ArrayAdapter());
    }

    public function testItIsQueuedOnceForTheBooksThatNeedIt(): void
    {
        $this->stored = ['1 books_thumb', '1 books_cover', '2 books_thumb'];
        $without = $this->book(3, cover: false);

        $this->warmup()->start($this->book(1), $without);
        $this->warmup()->start();
        $this->assertSame([null, []], [$this->progress->get(), $this->queued], 'Nothing to make');

        $this->warmup()->start($this->book(1), $this->book(2));
        $this->warmup()->start($this->book(5));
        $this->assertSame('queued', $this->progress->get()['status'] ?? null);
        $this->assertSame(['books:covers:warmup'], $this->queued, 'The one that waits makes the others too');
    }

    public function testTheSmallOnesComeFirst(): void
    {
        $this->book(1);
        $this->book(2);
        $this->stored = ['2 books_cover'];

        $this->warmup()->run();

        $this->assertSame(['1 books_thumb', '2 books_thumb', '1 books_cover'], $this->tried);
        $this->assertSame(['completed', 3, 3], $this->state());
        $this->assertSame([[1, 2]], $this->told);
    }

    public function testABookThatCannotBeDoneIsTriedOnce(): void
    {
        $this->book(4);
        $this->book(5);
        $this->seconds = 60;

        $this->warmup()->run();
        $this->assertSame(['queued', 4, 2], $this->state());
        $this->warmup()->run();

        $this->assertSame(['4 books_thumb', '5 books_thumb', '5 books_cover'], $this->tried, 'Not again in the next round, nor its large one');
        $this->assertSame(['completed', 3, 3], $this->state());
        $this->assertSame([['id' => 4, 'path' => '/Book 4.epub', 'library_id' => 9, 'shelf_id' => null, 'error' => 'No file']], $this->progress->get()['errors'] ?? null);

        $queued = $this->queued;
        $this->warmup()->start($this->books[5]);
        $this->assertSame($queued, $this->queued, 'It does not start a run when something else is done');
    }

    public function testABookDeletedMeanwhileIsNoError(): void
    {
        $this->book(5);
        $ids = [4, 5];

        $this->warmup(static function () use (&$ids): array {
            [$found, $ids] = [$ids, [5]];

            return $found;
        })->run();

        $this->assertSame(['completed', 2, 2], $this->state());
        $this->assertSame([], $this->progress->get()['errors'] ?? null);
    }

    public function testTheBookIsReadAgainForEachImage(): void
    {
        $this->book(1)->getBookMetadata()?->setCoverEntry('old.jpg', null);
        // An admin changes its cover between its two images
        $this->meanwhile = function (): void {
            $this->book(1)->getBookMetadata()?->setCoverEntry('new.jpg', null);
        };

        $this->warmup()->run();

        $this->assertSame(['old.jpg', 'new.jpg'], $this->entries);
    }

    public function testALongRunGoesOnInAnotherOne(): void
    {
        $this->book(1);
        $this->book(2);
        $this->seconds = 25;
        $this->warmup()->start($this->books[1]);

        $run = $this->warmup()->run();
        $this->assertSame(['queued', 4, 3], $this->state());
        $this->assertCount(2, $this->queued);

        // Meanwhile another book is added
        $this->warmup()->start($this->book(3));
        $this->assertCount(2, $this->queued);

        $this->assertSame($run['id'], $this->warmup()->run()['id'], 'The panel goes on with the same one');
        $this->assertSame(['completed', 6, 6], $this->state());
    }

    public function testWhatIsMissingSinceTheRunBegan(): void
    {
        $this->book(1);
        $this->meanwhile = function (): void {
            $this->warmup()->start($this->book(2));
        };

        $this->warmup()->run();
        $this->assertSame(['queued', 2, 2], $this->state());
        $this->assertCount(1, $this->queued);

        $this->warmup()->run();
        $this->assertSame(['completed', 4, 4], $this->state());
        $this->assertCount(1, $this->queued);
    }

    public function testThePagesAreToldEveryFewSecondsThenAtTheEnd(): void
    {
        $this->book(1);
        $this->book(2);
        $this->book(3);
        $this->seconds = 1;

        $this->warmup()->run();

        $this->assertSame([[1, 2, 3], [1, 2, 3]], $this->told);
    }

    private function book(int $id, bool $cover = true): Book
    {
        $library = new Library()->setName('Novels');
        new \ReflectionProperty(Library::class, 'id')->setValue($library, 9);
        $book = new Book()->setUrl("/Book $id.epub")->setLibrary($library)->setBookMetadata(new BookMetadata()->setCover($cover));
        new \ReflectionProperty(Book::class, 'id')->setValue($book, $id);
        if ($cover) {
            $this->books[$id] = $book;
        }

        return $book;
    }

    /**
     * @return array{string, int, int} status, total, processed
     */
    private function state(): array
    {
        $run = $this->progress->get();

        return [$run['status'], $run['total'], $run['processed']];
    }

    /**
     * @param (\Closure(): list<int>)|null $findIds the books with a cover, when they change during a run
     */
    private function warmup(?\Closure $findIds = null): CoverWarmup
    {
        $repository = $this->createStub(BookRepository::class);
        $repository->method('findIdsWithCover')->willReturnCallback($findIds ?? fn (): array => array_keys($this->books));
        // As Doctrine: a book that was read stays the same until clear()
        $managed = [];
        $find = function (int $id) use (&$managed): ?Book {
            return $managed[$id] ??= $this->books[$id] ?? null;
        };
        $repository->method('find')->willReturnCallback($find);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('clear')->willReturnCallback(static function () use (&$managed): void {
            $managed = [];
        });
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('isStored')->willReturnCallback(fn (string $path, string $filter): bool => in_array("$path $filter", $this->stored, true));
        $filterService = $this->createStub(FilterService::class);
        $filterService->method('warmUpCache')->willReturnCallback(function (string $path, string $filter) use ($find): bool {
            $this->tried[] = "$path $filter";
            $this->entries[] = $find((int) $path)?->getBookMetadata()?->getCoverPath();
            if ($path === '4') {
                throw new NotLoadableException('No file');
            }
            $this->clock->sleep($this->seconds);
            $this->stored[] = "$path $filter";
            [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
            $meanwhile === null || $meanwhile();

            return true;
        });
        $publisher = $this->createStub(BookUpdatePublisher::class);
        $publisher->method('covers')->willReturnCallback(function (array $books): void {
            $this->told[] = $books;
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (RunCommandMessage $message, array $stamps): Envelope {
            $this->assertSame(['operations_async'], $stamps[0]->getTransportNames());
            $this->assertFalse($message->throwOnFailure);
            $this->queued[] = $message->input;

            return new Envelope($message);
        });

        return new CoverWarmup($repository, $entityManager, $cacheManager, $filterService, $this->progress, $publisher, $bus, $this->clock);
    }
}
