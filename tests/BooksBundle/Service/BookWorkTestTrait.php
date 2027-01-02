<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\BookWorkRunner;
use App\BooksBundle\Service\CoverWarmup;
use App\BooksBundle\Service\Epub\EpubMetadataExtractor;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\Tests\BooksBundle\Epub\EpubFixture;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The runner of the operations on a list of books, on a temporary library (id 3) with real files: it records what is
 * queued, saved, told to the pages, and asked to the worker of the covers.
 */
trait BookWorkTestTrait
{
    private EpubFixture $fixture;
    private Library $library;
    private MockClock $clock;

    /** @var list<string> the commands sent to the worker, and "covers" */
    private array $queued = [];

    /** @var list<Book> each one that was saved, in order */
    private array $saved = [];

    /** @var list<array{?int, string}> the shelf and the action of each update for the pages */
    private array $told = [];

    /** @var list<list<Book>> the books of each time the covers were asked for */
    private array $covers = [];

    /** @var list<string> the books whose images were removed */
    private array $removedImages = [];

    /** How long it takes to save a book */
    private int $seconds = 0;

    /** What happens while the first book is saved */
    private ?\Closure $meanwhile = null;

    /** What the database says when a book is saved */
    private ?\Exception $databaseError = null;

    private bool $managerIsOpen = true;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->fixture->createFile('outside/Secret.epub', 'outside');
        mkdir($this->fixture->path('library'));
        $this->library = new Library()->setName('Novels')->setBasePath($this->fixture->path('library'));
        self::setId($this->library, 3);
        $this->clock = new MockClock();
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    private static function setId(object $entity, int $id): void
    {
        new \ReflectionProperty($entity, 'id')->setValue($entity, $id);
    }

    private function shelf(int $id, string $path): Shelf
    {
        $shelf = new Shelf()->setPath($path)->setLibrary($this->library);
        self::setId($shelf, $id);

        return $shelf;
    }

    private function writeEpub(string $name, string $title = 'The Main Title'): void
    {
        $this->fixture->create(EpubFixture::opf(
            <<<XML
                <dc:identifier id="pub-id">urn:uuid:1234</dc:identifier>
                <dc:title>{$title}</dc:title>
                <dc:creator opf:role="aut">Aki Author</dc:creator>
                <dc:creator opf:role="ill">Ito Illustrator</dc:creator>
                <dc:language>en</dc:language>
                <dc:date opf:event="publication">2019-02-21</dc:date>
                <meta name="calibre:series" content="The Calibre Saga"/>
                <meta name="calibre:series_index" content="2.0"/>
                <meta name="cover" content="img1"/>
                XML,
            '<item id="img1" href="Images/front.png" media-type="image/png"/>',
            version: '2.0',
            attributes: 'unique-identifier="pub-id"',
        ), ['OEBPS/Images/front.png' => EpubFixture::PNG], 'library/' . $name);
    }

    private function runner(): BookWorkRunner
    {
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('remove')->willReturnCallback(function (string $path): void {
            $this->removedImages[] = $path;
        });
        $updater = new BookMetadataUpdater(new EpubMetadataExtractor(new EpubPackageReader()), new BookFileLocator(), $cacheManager);
        $publisher = $this->createStub(BookUpdatePublisher::class);
        $publisher->method('publish')->willReturnCallback(function (Book $book, string $action): void {
            $this->told[] = [$book->getShelfId(), $action];
        });
        $covers = $this->createStub(CoverWarmup::class);
        $covers->method('start')->willReturnCallback(function (Book ...$books): void {
            $this->covers[] = $books;
            $this->queued[] = 'covers';
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (RunCommandMessage $message, array $stamps): Envelope {
            $this->assertSame(['operations_async'], $stamps[0]->getTransportNames());
            $this->assertFalse($message->throwOnFailure);
            $this->queued[] = $message->input;

            return new Envelope($message);
        });

        return new BookWorkRunner($updater, $publisher, $covers, $this->entityManager(), $bus, $this->clock);
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturnCallback(fn (): bool => $this->managerIsOpen);
        $persisted = null;
        $entityManager->method('persist')->willReturnCallback(static function (Book $book) use (&$persisted): void {
            $persisted = $book;
        });
        $entityManager->method('flush')->willReturnCallback(function () use (&$persisted): void {
            $this->clock->sleep($this->seconds);
            [$error, $this->databaseError] = [$this->databaseError, null];
            if ($error !== null) {
                $this->managerIsOpen = false;
                throw $error;
            }
            if ($persisted->getId() === null) {
                self::setId($persisted, 42 + count($this->saved));
            }
            $this->saved[] = $persisted;
            [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
            $meanwhile === null || $meanwhile();
        });

        return $entityManager;
    }

    /**
     * @param array<string, mixed>|null $run
     *
     * @return array{string, int, int} status, total, processed
     */
    private static function state(?array $run): array
    {
        self::assertNotNull($run);

        return [$run['status'], $run['total'], $run['processed']];
    }
}
