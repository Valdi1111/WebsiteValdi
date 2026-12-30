<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBooksController;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\BookAddProgress;
use App\BooksBundle\Service\BookFileLocator;
use App\Tests\BooksBundle\Epub\EpubFixture;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * GET /api/libraries/{library}/books/find-new on a temporary library: the .epub files not registered yet, any letter
 * case of the extension, as a flat list by path, each with its folder ("/" at the root), file name, size,
 * modification time (RFC 3339, UTC whatever the PHP time zone) and the shelf of its first-level folder, which is the
 * shelf POST /books will put it on (deeper files of that folder too). Symbolic links are left out, and a library whose
 * folder is not there answers 503. The action is called directly, as in
 * ApiBooksControllerTest.
 */
class ApiBooksFindNewTest extends TestCase
{
    private EpubFixture $fixture;
    private Library $library;
    private string $timezone;
    private BookAddProgress $adding;

    /** @var list<Library> libraries given to BookRepository::getRegisteredPaths() */
    private array $registeredLookups = [];

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        mkdir($this->fixture->path('library'));
        $this->library = (new Library())->setName('Test library')->setBasePath($this->fixture->path('library'));
        (new \ReflectionProperty(Library::class, 'id'))->setValue($this->library, 3);
        $this->adding = new BookAddProgress(new ArrayAdapter(), new LockFactory(new InMemoryStore()));
        // The modification time must come out in UTC even when PHP runs in another time zone
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Rome');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        $this->fixture->cleanup();
    }

    private function file(string $path, string $content, int $mtime): void
    {
        $absolute = $this->fixture->createFile('library' . $path, $content);
        touch($absolute, $mtime);
    }

    private function shelf(int $id, string $name, string $path): Shelf
    {
        $shelf = (new Shelf())->setName($name)->setPath($path);
        (new \ReflectionProperty(Shelf::class, 'id'))->setValue($shelf, $id);
        // Library::addBook() adds a shelf to the library (README §8)
        $this->library->addBook($shelf);

        return $shelf;
    }

    /**
     * @param list<string> $registered paths BookRepository::getRegisteredPaths() returns
     * @return array<string, mixed> the decoded answer
     */
    private function findNew(array $registered = []): array
    {
        $response = $this->request($registered);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());

        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $registered
     */
    private function request(array $registered = []): Response
    {
        $bookRepository = $this->createStub(BookRepository::class);
        $bookRepository->method('getRegisteredPaths')->willReturnCallback(function (Library $library) use ($registered): array {
            $this->registeredLookups[] = $library;

            return $registered;
        });
        $controller = new ApiBooksController($this->createStub(EntityManagerInterface::class), new BookFileLocator());
        $controller->setLibrary($this->library);
        $controller->setContainer(new Container());

        return $controller->apiBooksFindNew($bookRepository, $this->adding);
    }

    public function testTheNewFilesOfTheLibrary(): void
    {
        $this->shelf(5, 'Overlord shelf', '/Overlord');
        $this->shelf(6, 'Empty shelf', '/Nothing here');
        $this->file('/Root.epub', 'root', 86400);
        $this->file('/Overlord/Vol 1.epub', 'volume one', 1_700_000_000);
        $this->file('/Overlord/Part 2/Vol 3.epub', 'volume three', 1_750_000_000);
        $this->file('/Overlord/Registered.epub', 'already in the library', 1_700_000_000);
        $this->file('/Saga/Arc 1/Vol 1.epub', 'saga', 1_600_000_000);
        $this->file('/Saga/UPPER.EPUB', 'upper case', 1_650_000_000);
        $this->file('/Saga/notes.txt', 'not a book', 1_650_000_000);
        $this->file('/Saga/epub', 'no extension', 1_650_000_000);
        // Sorted byte by byte: capitals before small letters
        $this->file('/a.epub', 'small', 0);
        $this->file('/Z.epub', 'capital', 0);

        $data = $this->findNew(['/Overlord/Registered.epub', '/Gone.epub']);

        $this->assertSame(['files' => [
            [
                'path' => '/Overlord/Part 2/Vol 3.epub',
                'folder' => '/Overlord/Part 2',
                'file' => 'Vol 3.epub',
                'size' => 12,
                'modified' => '2025-06-15T15:06:40+00:00',
                // A deeper file of a shelf folder joins that shelf too
                'shelf' => ['id' => 5, 'name' => 'Overlord shelf'],
            ],
            [
                'path' => '/Overlord/Vol 1.epub',
                'folder' => '/Overlord',
                'file' => 'Vol 1.epub',
                'size' => 10,
                'modified' => '2023-11-14T22:13:20+00:00',
                'shelf' => ['id' => 5, 'name' => 'Overlord shelf'],
            ],
            [
                'path' => '/Root.epub',
                'folder' => '/',
                'file' => 'Root.epub',
                'size' => 4,
                'modified' => '1970-01-02T00:00:00+00:00',
                'shelf' => null,
            ],
            [
                'path' => '/Saga/Arc 1/Vol 1.epub',
                'folder' => '/Saga/Arc 1',
                'file' => 'Vol 1.epub',
                'size' => 4,
                'modified' => '2020-09-13T12:26:40+00:00',
                'shelf' => null,
            ],
            [
                'path' => '/Saga/UPPER.EPUB',
                'folder' => '/Saga',
                'file' => 'UPPER.EPUB',
                'size' => 10,
                'modified' => '2022-04-15T05:20:00+00:00',
                'shelf' => null,
            ],
            [
                'path' => '/Z.epub',
                'folder' => '/',
                'file' => 'Z.epub',
                'size' => 7,
                'modified' => '1970-01-01T00:00:00+00:00',
                'shelf' => null,
            ],
            [
                'path' => '/a.epub',
                'folder' => '/',
                'file' => 'a.epub',
                'size' => 5,
                'modified' => '1970-01-01T00:00:00+00:00',
                'shelf' => null,
            ],
        ]], $data);
        $this->assertSame([$this->library], $this->registeredLookups, 'The registered paths of this library');
    }

    public function testTheFilesThatAreStillQueuedAreLeftOut(): void
    {
        foreach (['/Added.epub', '/Failed.epub', '/New.epub', '/Queued.epub'] as $path) {
            $this->file($path, 'book', 86400);
        }
        $progress = $this->adding->of($this->library);
        // The worker did two files, and one of them could not be added
        $progress->save(['status' => 'running', 'work' => [['path' => '/Queued.epub', 'user' => 1]]] + $progress->queue());

        $this->assertSame(['/Failed.epub', '/New.epub'], array_column($this->findNew(['/Added.epub'])['files'], 'path'));
    }

    public function testNoNewFiles(): void
    {
        $this->file('/Root.epub', 'root', 86400);

        $this->assertSame(['files' => []], $this->findNew(['/Root.epub']));
    }

    public function testSymbolicLinksAreLeftOut(): void
    {
        $this->file('/Saga/Vol 1.epub', 'saga', 86400);
        $outside = dirname($this->fixture->createFile('outside/Secret.epub', 'secret'));
        symlink($outside, $this->fixture->path('library/Linked folder'));
        symlink($outside . '/Secret.epub', $this->fixture->path('library/Saga/Linked.epub'));
        symlink($outside . '/gone.epub', $this->fixture->path('library/Saga/Broken.epub'));
        // A loop
        symlink($this->fixture->path('library'), $this->fixture->path('library/Saga/Loop'));

        $this->assertSame(['/Saga/Vol 1.epub'], array_column($this->findNew()['files'], 'path'));
    }

    public function testALibraryWithoutItsFolderIsUnavailable(): void
    {
        $this->library->setBasePath($this->fixture->path('not mounted'));

        $response = $this->request();

        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode(), 'Not an empty list: nothing was looked at');
        $this->assertSame([
            'title' => 'Service Unavailable',
            'status' => 503,
            'detail' => 'The folder of the library cannot be reached: its disk may not be mounted.',
        ], json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR));
        $this->assertDirectoryDoesNotExist($this->fixture->path('not mounted'), 'An empty folder would hide the disk once mounted');
    }

    public function testAnEmptyLibrary(): void
    {
        $this->assertSame(['files' => []], $this->findNew());
    }
}
