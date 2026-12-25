<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookBookmark;
use App\BooksBundle\Entity\BookNote;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Route;

/**
 * Every route under /api/libraries/{library}, read from the router: the book or the shelf of another library is "not
 * found" (BookLibraryListener), also on the routes added after this test.
 *
 * - The listener looks at the entities the action receives: an action with {book} or {shelf} in its route must take
 *   them as entities, not as ids.
 * - Over HTTP, without a database: the entities are put in the identity map at each request, and the action is replaced
 *   by an empty answer once the listener let the request through, so the same requests also show that the book and the
 *   shelf of the right library do pass.
 */
class LibraryRoutesTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const array ENTITIES = ['book' => Book::class, 'shelf' => Shelf::class];

    /**
     * @return array<string, Route> the routes of a book or a shelf of a library, by name
     */
    private static function routes(): array
    {
        $routes = array_filter(
            static::getContainer()->get('router')->getRouteCollection()->all(),
            static fn (Route $route): bool => str_starts_with($route->getPath(), '/api/libraries/{library}/')
                && array_intersect(array_keys(self::ENTITIES), $route->compile()->getPathVariables()) !== [],
        );
        self::assertGreaterThan(50, count($routes));

        return $routes;
    }

    public function testEveryActionTakesTheBookOrTheShelfAsAnEntity(): void
    {
        self::bootKernel();
        foreach (self::routes() as $name => $route) {
            [$class, $method] = explode('::', $route->getDefault('_controller')) + [1 => '__invoke'];
            $types = array_map(static fn (\ReflectionParameter $parameter): string => (string) $parameter->getType(), new \ReflectionMethod($class, $method)->getParameters());
            foreach (array_intersect_key(self::ENTITIES, array_flip($route->compile()->getPathVariables())) as $variable => $entity) {
                self::assertContains($entity, $types, sprintf('%s: %s::%s() must take the {%s} of its route as a %s, or nothing checks its library.', $name, $class, $method, $variable, $entity));
            }
        }
    }

    public function testABookOrAShelfOfAnotherLibraryIsNotFoundOnAnyRoute(): void
    {
        $user = self::role('ROLE_USER_BOOKS', 'Books', 'Books');
        $this->roles = ['ROLE_USER_BOOKS' => $user, 'ROLE_ADMIN_BOOKS' => self::role('ROLE_ADMIN_BOOKS', 'Books admin', 'Books', $user)];
        $client = $this->clientWithEntities();
        $this->logIn($client, $this->createUser(['ROLE_ADMIN_BOOKS']));

        foreach (self::routes() as $name => $route) {
            $path = strtr($route->getPath(), [
                '{book}' => '11', '{shelf}' => '5', '{bookmark}' => '31', '{note}' => '41', '{type}' => 'read', '{path}' => 'OEBPS/a.xhtml',
            ]);
            $this->assertStringNotContainsString('{', strtr($path, ['{library}' => '']), "Give a value to the other variables of $name");
            $method = $route->getMethods()[0];

            $client->jsonRequest($method, self::url('books.domain_name', strtr($path, ['{library}' => '3'])));
            $this->assertSame(Response::HTTP_NO_CONTENT, $client->getResponse()->getStatusCode(), "$name: its own library");

            $client->jsonRequest($method, self::url('books.domain_name', strtr($path, ['{library}' => '4'])));
            $this->assertSame(Response::HTTP_NOT_FOUND, $client->getResponse()->getStatusCode(), "$name: another library");
            $this->assertStringContainsString(str_contains($route->getPath(), '{book}') ? 'Book not found.' : 'Shelf not found.', (string) $client->getResponse()->getContent(), $name);
        }
    }

    public function testWithoutTheRoleNothingIsSaid(): void
    {
        $user = self::role('ROLE_USER_BOOKS', 'Books', 'Books');
        $this->roles = ['ROLE_USER_BOOKS' => $user];
        $client = $this->clientWithEntities();
        $this->logIn($client, $this->createUser(['ROLE_USER_BOOKS']));

        foreach (['3', '4'] as $library) {
            $client->request('DELETE', self::url('books.domain_name', "/api/libraries/$library/books/11"));

            $this->assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode(), 'The role is checked first');
        }
    }

    /**
     * Library 3 has the book 11 and the shelf 5, library 4 nothing.
     */
    private function clientWithEntities(): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $dispatcher = static::getContainer()->get('event_dispatcher');
        // At each request: Doctrine is reset before
        $dispatcher->addListener(KernelEvents::REQUEST, static function (RequestEvent $event): void {
            // The error page is a sub-request
            if (!$event->isMainRequest()) {
                return;
            }
            $library = (new Library())->setName('Novels');
            $book = (new Book())->setUrl('/Saga/Vol 1.epub')->setLibrary($library);
            $entities = [
                [$library, 3],
                [(new Library())->setName('Empty'), 4],
                [$book, 11],
                [(new Shelf())->setName('Saga')->setPath('/Saga')->setLibrary($library), 5],
                [(new BookBookmark())->setBook($book), 31],
                [(new BookNote())->setBook($book), 41],
            ];
            foreach ($entities as [$entity, $id]) {
                (new \ReflectionProperty($entity, 'id'))->setValue($entity, $id);
                static::getContainer()->get('doctrine')->getManager()->getUnitOfWork()->registerManaged($entity, ['id' => $id], []);
            }
        }, 1000);
        // Right after BookLibraryListener (-10050), before the body of the request is read
        $dispatcher->addListener(KernelEvents::CONTROLLER_ARGUMENTS, static function (ControllerArgumentsEvent $event): void {
            if (!$event->isMainRequest()) {
                return;
            }
            $event->setController(static fn (): Response => new Response(status: Response::HTTP_NO_CONTENT));
            $event->setArguments([]);
        }, -10060);

        return $client;
    }
}
