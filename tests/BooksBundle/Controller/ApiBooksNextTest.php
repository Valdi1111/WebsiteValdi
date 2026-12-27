<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBooksController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookFolderGrouper;
use App\BooksBundle\Service\NextBookFinder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * GET …/books/{book}/next: the next volume as the lists give a book, null after the last one. NextBookFinderTest covers
 * which one it is, LibraryRoutesTest a book of another library. The action is called directly, as in
 * ApiBooksAddControllerTest.
 */
class ApiBooksNextTest extends TestCase
{
    /** @var array<string, mixed> context of the last serialization */
    private array $context = [];

    private function next(Book $book, Book ...$others): mixed
    {
        $repository = $this->createStub(BookRepository::class);
        $repository->method('findByShelf')->willReturn([$book, ...$others]);
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturnCallback(function (mixed $data, string $format, array $context): string {
            $this->context = $context;

            return json_encode($data instanceof Book ? ['url' => $data->getUrl()] : $data, JSON_THROW_ON_ERROR);
        });
        $container = new Container();
        $container->set('serializer', $serializer);
        $controller = new ApiBooksController($this->createStub(EntityManagerInterface::class), new BookFileLocator());
        $controller->setContainer($container);

        $response = $controller->apiBooksIdNext($book, new NextBookFinder($repository, new BookFolderGrouper()));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());

        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testTheNextVolumeOrNull(): void
    {
        $shelf = (new Shelf())->setName('Saga')->setPath('/Saga');
        $library = (new Library())->setName('Novels');
        $first = (new Book())->setUrl('/Saga/Vol 1.epub')->setLibrary($library)->setShelf($shelf);
        $second = (new Book())->setUrl('/Saga/Vol 2.epub')->setLibrary($library)->setShelf($shelf);

        $this->assertSame(['url' => '/Saga/Vol 2.epub'], $this->next($first, $second));
        $this->assertSame(['book:list'], $this->context['groups']);
        $this->assertSame(BookMetadataNormalizer::FILTER_THUMB, $this->context[BookMetadataNormalizer::FILTER_TYPE]);

        $this->assertNull($this->next($second, $first));
    }
}
