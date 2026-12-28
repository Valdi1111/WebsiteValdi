<?php

namespace App\Tests\MangaBundle\Controller;

use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\PartType;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use App\Tests\MangaBundle\MangaFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Route;

/**
 * Every route under /api/libraries/{library}, read from the router: the series or the part of another library, or an
 * ignored one, is "not found" (MangaLibraryListener), also on the routes added after this test. As the LibraryRoutesTest of the books:
 *
 * - The listener looks at the entities the action receives: an action with {series} or {part} in its route must take
 *   them as entities, not as ids.
 * - Over HTTP, without a database: the entities are put in the identity map at each request, and the action is replaced
 *   by an empty answer once the listener let the request through, so the same requests also show that the series and the
 *   part of the right library do pass.
 */
class LibraryRoutesTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const array ENTITIES = ['series' => Series::class, 'part' => Part::class];

    public function testEveryActionTakesTheSeriesOrThePartAsAnEntity(): void
    {
        self::bootKernel();
        foreach (self::routes() as $name => $route) {
            [$class, $method] = explode('::', $route->getDefault('_controller'));
            $types = array_map(static fn (\ReflectionParameter $parameter): string => (string) $parameter->getType(), new \ReflectionMethod($class, $method)->getParameters());
            foreach (array_intersect_key(self::ENTITIES, array_flip($route->compile()->getPathVariables())) as $variable => $entity) {
                self::assertContains($entity, $types, sprintf('%s: %s::%s() must take the {%s} of its route as a %s, or nothing checks its library.', $name, $class, $method, $variable, $entity));
            }
        }
    }

    public function testASeriesOrAPartOfAnotherLibraryIsNotFoundOnAnyRoute(): void
    {
        $client = $this->client('ROLE_ADMIN_MANGA');

        foreach (self::routes() as $name => $route) {
            $path = strtr($route->getPath(), ['{series}' => '5', '{part}' => '11', '{page}' => '1']);
            $this->assertStringNotContainsString('{', strtr($path, ['{library}' => '']), "Give a value to the other variables of $name");
            $method = $route->getMethods()[0];

            $client->jsonRequest($method, self::url('manga.domain_name', strtr($path, ['{library}' => '3'])));
            $this->assertSame(Response::HTTP_NO_CONTENT, $client->getResponse()->getStatusCode(), "$name: its own library");

            $message = str_contains($route->getPath(), '{part}') ? 'Part not found.' : 'Series not found.';
            // Series 6 and part 12 are in library 3 too, and ignored
            foreach (['another library' => strtr($path, ['{library}' => '4']), 'ignored' => strtr($route->getPath(), ['{library}' => '3', '{series}' => '6', '{part}' => '12', '{page}' => '1'])] as $case => $wrong) {
                $client->jsonRequest($method, self::url('manga.domain_name', $wrong));
                $this->assertSame(Response::HTTP_NOT_FOUND, $client->getResponse()->getStatusCode(), "$name: $case");
                $this->assertStringContainsString($message, (string) $client->getResponse()->getContent(), $name);
            }
        }
    }

    public function testEveryControllerBelowALibraryResolvesIt(): void
    {
        self::bootKernel();
        foreach (static::getContainer()->get('router')->getRouteCollection() as $name => $route) {
            $class = explode('::', (string) $route->getDefault('_controller'))[0];
            if (str_starts_with($name, 'manga_api_') && str_starts_with($route->getPath(), '/api/libraries/{library}/')) {
                self::assertNotSame([], new \ReflectionClass($class)->getAttributes(ResolveEntityFromRoute::class), $class);
            }
        }
    }

    public function testWithoutTheRoleNothingIsSaid(): void
    {
        $client = $this->client('ROLE_USER_MANGA');

        foreach (['3', '4'] as $library) {
            $client->request('PUT', self::url('manga.domain_name', "/api/libraries/$library/series/5"));

            $this->assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode(), 'The role is checked first');
        }
    }

    /**
     * @return array<string, Route> the routes of a series or a part of a library, by name
     */
    private static function routes(): array
    {
        $routes = array_filter(
            static::getContainer()->get('router')->getRouteCollection()->all(),
            static fn (Route $route, string $name): bool => str_starts_with($name, 'manga_api_')
                && str_starts_with($route->getPath(), '/api/libraries/{library}/')
                && array_intersect(array_keys(self::ENTITIES), $route->compile()->getPathVariables()) !== [],
            ARRAY_FILTER_USE_BOTH,
        );
        self::assertGreaterThan(5, count($routes));

        return $routes;
    }

    /**
     * Library 3 has the series 5 and the part 11, and the series 6 and the part 12, which are ignored. Library 4 has nothing.
     */
    private function client(string $role): KernelBrowser
    {
        $user = self::role('ROLE_USER_MANGA', 'User manga', 'MangaBundle');
        $this->roles = ['ROLE_USER_MANGA' => $user, 'ROLE_ADMIN_MANGA' => self::role('ROLE_ADMIN_MANGA', 'Admin manga', 'MangaBundle', $user)];
        $client = $this->createClientWithoutDatabase();
        $this->logIn($client, $this->createUser([$role]));
        $dispatcher = static::getContainer()->get('event_dispatcher');
        // At each request: Doctrine is reset before
        $dispatcher->addListener(KernelEvents::REQUEST, static function (RequestEvent $event): void {
            // The error page is a sub-request
            if (!$event->isMainRequest()) {
                return;
            }
            $library = MangaFixture::library(3);
            $series = new Series($library, 'A');
            $ignored = new Series($library, 'B')->setState(DiskState::Ignored);
            foreach ([
                [$library, 3],
                [MangaFixture::library(4), 4],
                [$series, 5],
                [$ignored, 6],
                [new Part($series, 'Chapter 1.zip', PartType::Archive), 11],
                [new Part($series, 'Chapter 2.zip', PartType::Archive)->setState(DiskState::Ignored), 12],
            ] as [$entity, $id]) {
                new \ReflectionProperty($entity, 'id')->setValue($entity, $id);
                static::getContainer()->get('doctrine')->getManager()->getUnitOfWork()->registerManaged($entity, ['id' => $id], []);
            }
        }, 1000);
        // Right after MangaLibraryListener (-10050), before the body of the request is read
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
