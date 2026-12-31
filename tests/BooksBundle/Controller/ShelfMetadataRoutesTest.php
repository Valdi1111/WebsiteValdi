<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ShelfMetadataController;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfMetadata;
use App\BooksBundle\Model\Api\ShelfFolderInput;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\Metadata\CoverManager;
use App\BooksBundle\Service\Metadata\ShelfMetadataRefresher;
use App\BooksBundle\Service\Metadata\ShelfMetadataUpdater;
use App\BooksBundle\Service\Release\RanobeDbClient;
use App\BooksBundle\Service\ShelfView;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\SeriesMetadataInput;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The routes of the metadata of a shelf and of its sub-folders through the whole stack, without a database: who may call them, what their bodies
 * become, and what an error of another site says. The services have their own tests. Library 3 has the shelf 5.
 */
class ShelfMetadataRoutesTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string SHELF = '/api/libraries/3/shelves/5';

    public function testAReaderOnlyReadsTheShelf(): void
    {
        $client = $this->client('ROLE_USER_BOOKS');

        foreach ([
            ['GET', '/api/metadata/search?q=a'],
            ['GET', '/api/ranobedb/search?q=a'],
            ['GET', '/api/translation-groups'],
            ['PUT', self::SHELF],
            ['PUT', self::SHELF . '/match'],
            ['PUT', self::SHELF . '/metadata'],
            ['PUT', self::SHELF . '/part'],
            ['PUT', self::SHELF . '/part/match'],
            ['PUT', self::SHELF . '/part/metadata'],
            ['GET', self::SHELF . '/covers'],
            ['PUT', self::SHELF . '/cover'],
            ['POST', self::SHELF . '/cover'],
            ['DELETE', self::SHELF . '/cover'],
        ] as [$method, $path]) {
            $client->jsonRequest($method, self::url('books.domain_name', $path));
            $this->assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode(), "$method $path");
        }

        $client->request('GET', self::url('books.domain_name', self::SHELF));
        self::assertResponseIsSuccessful();
        $this->assertSame(['detail' => 'of shelf 5'], self::jsonResponse($client));
    }

    public function testASearchFindsTheNovels(): void
    {
        $client = $this->client('ROLE_ADMIN_BOOKS');
        $this->mangaBaka(new MockResponse((string) file_get_contents(__DIR__ . '/../../CoreBundle/Fixtures/mangabaka/search-novel.json')));

        $client->request('GET', self::url('books.domain_name', '/api/metadata/search?q=Spice'));

        $results = self::jsonResponse($client)['results'];
        $this->assertSame([[84752, 'Spice & Wolf', 'novel'], [85198, 'Wolf & Parchment: New Theory Spice & Wolf', 'novel']], array_map(static fn (array $result): array => [$result['id'], $result['title'], $result['type']], $results));

        $client->request('GET', self::url('books.domain_name', '/api/metadata/search?q=%20'));
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testASearchOnRanobeDb(): void
    {
        $client = $this->client('ROLE_ADMIN_BOOKS');
        $results = [['id' => 677, 'title' => 'Spice and Wolf']];
        $ranobeDb = $this->createMock(RanobeDbClient::class);
        $ranobeDb->expects($this->exactly(2))->method('search')->with('Spice')->willReturnOnConsecutiveCalls($results, $this->throwException(new TransportException()));
        static::getContainer()->set(RanobeDbClient::class, $ranobeDb);

        $client->request('GET', self::url('books.domain_name', '/api/ranobedb/search?q=%20Spice'));
        $this->assertSame(['results' => $results], self::jsonResponse($client));

        $client->request('GET', self::url('books.domain_name', '/api/ranobedb/search?q=Spice'));
        self::assertResponseStatusCodeSame(Response::HTTP_SERVICE_UNAVAILABLE);
        $this->assertSame('RanobeDB does not answer: try again later.', self::jsonResponse($client)['detail']);

        $client->request('GET', self::url('books.domain_name', '/api/ranobedb/search?q=%20'));
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testTheTranslationGroups(): void
    {
        $client = $this->client('ROLE_ADMIN_BOOKS');
        static::getContainer()->set(ShelfRepository::class, $this->createConfiguredStub(ShelfRepository::class, ['findTranslationGroups' => ['Some group']]));

        $client->request('GET', self::url('books.domain_name', '/api/translation-groups'));

        $this->assertSame(['translation_groups' => ['Some group']], self::jsonResponse($client));
    }

    public function testTheMatch(): void
    {
        $client = $this->client('ROLE_ADMIN_BOOKS');
        $updater = $this->createMock(ShelfMetadataUpdater::class);
        $updater->expects($this->once())->method('update')->with(self::anything(), 84752, false, true);
        $updater->expects($this->once())->method('unmatch');
        static::getContainer()->set(ShelfMetadataUpdater::class, $updater);

        foreach ([84752, null] as $id) {
            $client->jsonRequest('PUT', self::url('books.domain_name', self::SHELF . '/match'), ['mangabaka_id' => $id]);
            self::assertResponseIsSuccessful();
            $this->assertSame(['detail' => 'of shelf 5'], self::jsonResponse($client));
        }

        $client->jsonRequest('PUT', self::url('books.domain_name', self::SHELF . '/match'), ['mangabaka_id' => 0]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    #[TestWith([true, 84752, 1])]
    #[TestWith([false, 84752, 0])]
    #[TestWith([true, null, 0])]
    public function testTheSubFoldersAreLookedForInTheNewSaga(bool $hasSubFolders, ?int $id, int $queued): void
    {
        $client = $this->client('ROLE_ADMIN_BOOKS', $hasSubFolders);
        static::getContainer()->set(ShelfMetadataUpdater::class, $this->createStub(ShelfMetadataUpdater::class));
        $refresher = $this->createMock(ShelfMetadataRefresher::class);
        $refresher->expects($this->exactly($queued))->method('startAgain');
        static::getContainer()->set(ShelfMetadataRefresher::class, $refresher);

        $client->jsonRequest('PUT', self::url('books.domain_name', self::SHELF . '/match'), ['mangabaka_id' => $id]);

        self::assertResponseIsSuccessful();
    }

    public function testAMatchWhenMangaBakaDoesNotAnswer(): void
    {
        $client = $this->client('ROLE_ADMIN_BOOKS');
        $this->mangaBaka(new MockResponse('', ['http_code' => 500]));

        $client->jsonRequest('PUT', self::url('books.domain_name', self::SHELF . '/match'), ['mangabaka_id' => 84752]);

        self::assertResponseStatusCodeSame(Response::HTTP_SERVICE_UNAVAILABLE);
        $this->assertSame('MangaBaka does not answer as it should: try again later.', self::jsonResponse($client)['detail']);
    }

    public function testAnEdit(): void
    {
        $shelf = new Shelf()->setName('My name');
        $metadata = new ShelfMetadata($shelf)->lock('title');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->exactly(2))->method('flush');
        $repository = $this->createConfiguredStub(ShelfMetadataRepository::class, ['findOrNew' => $metadata]);
        $controller = new ShelfMetadataController($this->createConfiguredStub(ShelfView::class, ['detail' => ['id' => 5]]), $this->createStub(CoverManager::class));
        $controller->setContainer(new Container());

        $response = $controller->edit(new User(), $shelf, new SeriesMetadataInput(' A text. ', year: 2006), $repository, $entityManager);

        $this->assertSame('{"id":5}', $response->getContent());
        $this->assertSame(['A text.', 2006, ['title', 'description', 'year']], [$metadata->getDescription(), $metadata->getYear(), $metadata->getLockedFields()], 'What changes is locked');
        $this->assertNull($metadata->getProviderTitle());

        $controller->edit(new User(), $shelf, new SeriesMetadataInput('A text.', year: 2006, locked: ['year', 'path']), $repository, $entityManager);
        $this->assertSame(['year'], $metadata->getLockedFields(), 'A lock can be taken off');
        $this->assertTrue($metadata->followsTitle('My name', 'Folder'), 'The next title takes the place of the name');
    }

    public function testASubFolder(): void
    {
        $client = $this->client('ROLE_ADMIN_BOOKS');
        $updater = $this->createMock(ShelfMetadataUpdater::class);
        $updater->expects($this->once())->method('update')->with(self::anything(), 84752, false, true, 'Part 2');
        $updater->expects($this->once())->method('unmatch')->with(self::anything(), 'Part 2');
        static::getContainer()->set(ShelfMetadataUpdater::class, $updater);

        foreach ([84752, null] as $id) {
            $client->jsonRequest('PUT', self::url('books.domain_name', self::SHELF . '/part/match'), ['folder' => 'Part 2', 'mangabaka_id' => $id]);
            self::assertResponseIsSuccessful();
            $this->assertSame(['section' => 'Part 2'], self::jsonResponse($client));
        }

        foreach ([
            ['', ['folder' => '', 'ranobedb_id' => 9]], ['', ['folder' => 'Part 2', 'ranobedb_id' => 0]], ['', ['folder' => 'Part 2', 'original_url' => 'side']],
            ['/match', ['mangabaka_id' => 84752]], ['/metadata', ['folder' => 'Part 2', 'year' => 20]],
        ] as [$path, $body]) {
            $client->jsonRequest('PUT', self::url('books.domain_name', self::SHELF . '/part' . $path), $body);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        foreach (['', '/match', '/metadata'] as $path) {
            $client->jsonRequest('PUT', self::url('books.domain_name', self::SHELF . '/part' . $path), ['folder' => 'Gone', 'mangabaka_id' => 1]);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
            $this->assertSame('No book of the shelf is in this folder.', self::jsonResponse($client)['detail']);
        }
    }

    public function testAnEditOfASubFolder(): void
    {
        $shelf = new Shelf();
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())->method('flush');
        $controller = new ShelfMetadataController($this->createConfiguredStub(ShelfView::class, ['section' => ['name' => 'Part 2']]), $this->createStub(CoverManager::class));
        $controller->setContainer(new Container());

        $response = $controller->editPart($shelf, new ShelfFolderInput('Part 2'), new SeriesMetadataInput(' A text. ', year: 2006), $entityManager);

        $this->assertSame('{"name":"Part 2"}', $response->getContent());
        $part = $shelf->findPart('Part 2');
        $this->assertSame(['A text.', 2006, ['description', 'year']], [$part->getDescription(), $part->getYear(), $part->getLockedFields()]);
    }

    public function testMetadataThatAreNotSaved(): void
    {
        $client = $this->client('ROLE_ADMIN_BOOKS');
        $repository = $this->createMock(ShelfMetadataRepository::class);
        $repository->expects($this->never())->method(self::anything());
        static::getContainer()->set(ShelfMetadataRepository::class, $repository);

        foreach ([['status' => 'read'], ['year' => 20], ['authors' => [['a']]]] as $body) {
            $client->jsonRequest('PUT', self::url('books.domain_name', self::SHELF . '/metadata'), $body);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        foreach ([['name' => ''], ['name' => 'Saga', 'original_url' => 'saga'], ['name' => 'Saga', 'translation_group' => str_repeat('a', 256)]] as $body) {
            $client->jsonRequest('PUT', self::url('books.domain_name', self::SHELF), $body);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function testTheCovers(): void
    {
        $client = $this->client('ROLE_ADMIN_BOOKS');
        $covers = $this->createMock(CoverManager::class);
        $covers->method('all')->willReturn([['id' => 1, 'url' => 'https://…', 'label' => 'Volume 1']]);
        $covers->expects($this->once())->method('choose')->with(self::anything(), 1);
        $covers->expects($this->once())->method('upload')->with(self::anything(), 'image');
        $covers->expects($this->once())->method('reset');
        static::getContainer()->set(CoverManager::class, $covers);
        file_put_contents($file = (string) tempnam(sys_get_temp_dir(), 'books-cover'), 'image');

        $client->request('GET', self::url('books.domain_name', self::SHELF . '/covers'));
        $this->assertSame(['Volume 1'], array_column(self::jsonResponse($client)['covers'], 'label'));

        $client->jsonRequest('PUT', self::url('books.domain_name', self::SHELF . '/cover'), ['cover' => 1]);
        $this->assertSame(['detail' => 'of shelf 5'], self::jsonResponse($client));

        $client->request('POST', self::url('books.domain_name', self::SHELF . '/cover'), files: ['file' => new UploadedFile($file, 'cover.jpg', test: true)]);
        $this->assertSame(['detail' => 'of shelf 5'], self::jsonResponse($client));

        $client->request('DELETE', self::url('books.domain_name', self::SHELF . '/cover'));
        $this->assertSame(['detail' => 'of shelf 5'], self::jsonResponse($client));

        $client->request('POST', self::url('books.domain_name', self::SHELF . '/cover'));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame('Choose an image to upload.', self::jsonResponse($client)['detail']);
        @unlink($file);
    }

    private function mangaBaka(MockResponse $answer): void
    {
        static::getContainer()->set(MangaBakaClient::class, new MangaBakaClient(new MockHttpClient($answer, 'https://api.mangabaka.org'), new MockClock(), new RequestStack()));
    }

    private function client(string $role, bool $hasSubFolders = false): KernelBrowser
    {
        $user = self::role('ROLE_USER_BOOKS', 'Books', 'Books');
        $this->roles = ['ROLE_USER_BOOKS' => $user, 'ROLE_ADMIN_BOOKS' => self::role('ROLE_ADMIN_BOOKS', 'Books admin', 'Books', $user)];
        $client = $this->createClientWithoutDatabase();
        $this->logIn($client, $this->createUser([$role]));
        $view = $this->createStub(ShelfView::class);
        $view->method('detail')->willReturnCallback(static fn (object $user, Shelf $shelf): array => ['detail' => 'of shelf ' . $shelf->getId()]);
        $view->method('section')->willReturnCallback(static fn (Shelf $shelf, string $folder): array => $folder === 'Gone' ? throw MetadataException::notFound('No book of the shelf is in this folder.') : ['section' => $folder]);
        $view->method('hasSubFolders')->willReturn($hasSubFolders);
        static::getContainer()->set(ShelfView::class, $view);
        // At each request: Doctrine is reset before
        static::getContainer()->get('event_dispatcher')->addListener(KernelEvents::REQUEST, static function (RequestEvent $event): void {
            if (!$event->isMainRequest()) {
                return;
            }
            $library = new Library()->setName('Novels');
            foreach ([[$library, 3], [new Shelf()->setName('Saga')->setPath('/Saga')->setLibrary($library), 5]] as [$entity, $id]) {
                new \ReflectionProperty($entity, 'id')->setValue($entity, $id);
                static::getContainer()->get('doctrine')->getManager()->getUnitOfWork()->registerManaged($entity, ['id' => $id], []);
            }
        }, 1000);

        return $client;
    }
}
