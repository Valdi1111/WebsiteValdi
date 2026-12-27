<?php

namespace App\Tests\MangaBundle\Controller;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\ShelfRepository;
use App\CoreBundle\Model\StandardTable\TableConfiguration;
use App\CoreBundle\Model\StandardTable\TableParameters;
use App\MangaBundle\Entity\ListLink;
use App\MangaBundle\Entity\ListManga;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\ListMangaStatus;
use App\MangaBundle\Model\ListMangaType;
use App\MangaBundle\Repository\ListLinkRepository;
use App\MangaBundle\Repository\ListMangaRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\MangaBundle\Service\ListLinker;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use App\Tests\MangaBundle\MangaFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The manga list of a tracker over HTTP: the rows and the entries with what the user owns, its filter, the choice of a
 * link and the refresh. Entry 105398 is linked to series 6, entry 86274 is a light novel linked to shelf 36.
 * MangaRoutesTest covers the roles of the manga.
 */
class ApiListControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const array SERIES = ['kind' => 'series', 'id' => 6, 'library_id' => 1, 'title' => 'Solo Leveling', 'volumes' => 13, 'chapters' => 0, 'url' => null];

    /** @var array<string, string> the condition on the ids of each query of the table */
    private array $conditions = [];

    /** @var array{ListManga, Series|Shelf|null}|null what an admin chose */
    private ?array $chosen = null;

    public function testAnEntry(): void
    {
        $client = $this->client(['ROLE_USER_MANGA']);

        ['entry' => $entry, 'owned' => $owned, 'manual' => $manual] = $this->json($client, 'GET', '/105398');

        $this->assertSame([105398, 'anilist', 'Na Honjaman Level Up', 'Solo Leveling'], [$entry['id'], $entry['tracker'], $entry['title'], $entry['title_en']]);
        $this->assertSame(['reading', 'manhwa', 110, 179, 9], [$entry['status'], $entry['media_type'], $entry['num_chapters_read'], $entry['num_chapters'], $entry['score']]);
        $this->assertSame([self::SERIES, true], [$owned, $manual]);

        foreach (['anilist/1', 'myanimelist/105398', 'kitsu/105398'] as $path) {
            $client->request('GET', self::url('manga.domain_name', "/api/list/$path"));
            $this->assertSame(Response::HTTP_NOT_FOUND, $client->getResponse()->getStatusCode(), $path);
        }
    }

    public function testAShelfIsOnlyForWhoHasTheBooks(): void
    {
        $this->assertSame(
            ['kind' => 'shelf', 'id' => null, 'library_id' => null, 'title' => null, 'volumes' => 21, 'chapters' => 0, 'url' => null],
            $this->json($this->client(['ROLE_USER_MANGA']), 'GET', '/86274')['owned'],
        );

        self::ensureKernelShutdown();
        $owned = $this->json($this->client(['ROLE_USER_MANGA', 'ROLE_USER_BOOKS']), 'GET', '/86274')['owned'];
        $this->assertSame([36, 'Arifureta', self::url('books.domain_name', '/libraries/5/shelves/36')], [$owned['id'], $owned['title'], $owned['url']]);
    }

    /**
     * @return iterable<string, array{array<mixed>, ?string}> the filter on "owned", and the condition of the query
     */
    public static function filters(): iterable
    {
        yield 'none' => [[], null];
        yield 'owned' => [['owned' => [['operator' => 'in', 'value' => ['owned']]]], 'e.id IN (:owned)'];
        yield 'not owned' => [['owned' => ['operator' => 'in', 'value' => ['not_owned']]], 'e.id NOT IN (:owned)'];
        yield 'both' => [['owned' => [['operator' => 'in', 'value' => ['owned', 'not_owned']]]], null];
    }

    /**
     * @param array<mixed> $filters
     */
    #[DataProvider('filters')]
    public function testTheTable(array $filters, ?string $condition): void
    {
        $client = $this->client(['ROLE_USER_MANGA']);

        $client->request('GET', self::url('manga.domain_name', '/api/list/anilist/table'), ['filters' => $filters + ['title' => [['operator' => 'like', 'value' => 'a']]]]);

        self::assertResponseIsSuccessful();
        $this->assertSame([['id' => 105398, 'owned' => self::SERIES], ['id' => 1, 'owned' => null]], self::jsonResponse($client)['rows']);
        $this->assertSame(['rows' => $condition, 'count' => $condition, 'total_count' => null], $this->conditions);
    }

    public function testWhatAnEntryCanBeLinkedTo(): void
    {
        $client = $this->client(['ROLE_USER_MANGA', 'ROLE_ADMIN_MANGA', 'ROLE_USER_BOOKS']);

        $this->assertSame([
            ['id' => 6, 'title' => 'Solo Leveling', 'place' => 'Manga'],
            ['id' => 7, 'title' => 'Renamed', 'place' => 'Manhwa: Folder'],
        ], $this->json($client, 'GET', '/105398/targets')['targets']);
        $this->assertSame([['id' => 36, 'title' => 'Arifureta', 'place' => 'Light Novel']], $this->json($client, 'GET', '/86274/targets')['targets']);
    }

    public function testAnAdminChooses(): void
    {
        $client = $this->client(['ROLE_USER_MANGA', 'ROLE_ADMIN_MANGA', 'ROLE_USER_BOOKS']);

        $this->assertSame(['entry', 'owned', 'manual'], array_keys($this->json($client, 'PUT', '/105398/link', ['target' => 7])));
        $this->assertSame([105398, 'Folder'], [$this->chosen[0]->getId(), $this->chosen[1]->getPath()]);
        $this->json($client, 'PUT', '/86274/link', ['target' => 36]);
        $this->assertInstanceOf(Shelf::class, $this->chosen[1]);
        $this->json($client, 'PUT', '/86274/link', ['target' => null]);
        $this->assertNull($this->chosen[1]);

        $this->chosen = null;
        foreach (['105398' => 'Series not found.', '86274' => 'Shelf not found.'] as $id => $message) {
            $this->assertSame($message, $this->json($client, 'PUT', "/$id/link", ['target' => 404], Response::HTTP_NOT_FOUND)['detail']);
        }
        $this->assertNull($this->chosen);
    }

    public function testAShelfIsNotChosenWithoutTheBooks(): void
    {
        $client = $this->client(['ROLE_USER_MANGA', 'ROLE_ADMIN_MANGA']);

        $this->json($client, 'GET', '/86274/targets', status: Response::HTTP_FORBIDDEN);
        $this->json($client, 'PUT', '/86274/link', ['target' => null], Response::HTTP_FORBIDDEN);
        $this->assertNull($this->chosen);
        $this->json($client, 'PUT', '/105398/link', ['target' => 6]);
    }

    public function testTheSearchAndTheRefresh(): void
    {
        $client = $this->client(['ROLE_USER_MANGA', 'ROLE_ADMIN_MANGA']);

        $client->request('POST', self::url('manga.domain_name', '/api/list/link'));
        self::assertResponseIsSuccessful();
        $this->assertSame(['linked' => 40, 'added' => 2], self::jsonResponse($client));

        $this->json($client, 'POST', '/refresh');
        $queued = static::getContainer()->get('messenger.transport.core_async')->getSent();
        $this->assertCount(1, $queued);
        $this->assertEquals(new RunCommandMessage('manga:list:refresh --tracker anilist'), $queued[0]->getMessage());
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function json(KernelBrowser $client, string $method, string $path, array $body = [], int $status = Response::HTTP_OK): array
    {
        $client->jsonRequest($method, self::url('manga.domain_name', '/api/list/anilist' . $path), $body);
        self::assertResponseStatusCodeSame($status);

        return self::jsonResponse($client);
    }

    /**
     * @param list<string> $roles
     */
    private function client(array $roles): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $entries = [
            '105398' => new ListManga()->setId(105398)->setTracker('anilist')->setTitle('Na Honjaman Level Up')->setTitleEn('Solo Leveling')
                ->setStatus(ListMangaStatus::reading)->setMediaType(ListMangaType::manhwa)->setNumChapters(179)->setNumChaptersRead(110)->setScore(9),
            '86274' => new ListManga()->setId(86274)->setTracker('anilist')->setTitle('Arifureta')->setMediaType(ListMangaType::light_novel),
        ];
        $condition = function (TableConfiguration $config): ?string {
            $qb = new QueryBuilder($this->createStub(EntityManagerInterface::class));
            ($config->getQueryModifier())($qb, 'e');
            $this->assertSame('anilist', $qb->getParameter('fixedTracker')->getValue());
            $ids = $qb->getParameter('owned')?->getValue();
            $this->assertContains($ids, [null, [105398, 86274]]);

            return array_find($qb->getDQLPart('where')->getParts(), static fn (string $part): bool => str_contains($part, ':owned'));
        };
        $listRepository = $this->createStub(ListMangaRepository::class);
        $listRepository->method('findOneBy')->willReturnCallback(static fn (array $criteria): ?ListManga => $criteria['tracker'] === 'anilist' ? $entries[$criteria['id']] ?? null : null);
        $listRepository->method('getTableRows')->willReturnCallback(function (TableParameters $params, TableConfiguration $config) use ($condition): array {
            $this->assertSame(['title'], array_keys($params->getFilters()), '"owned" is not a column');
            $this->conditions['rows'] = $condition($config);

            return array_map(static fn (int $id): array => ($config->getRowTransformer())(['id' => $id], null), [105398, 1]);
        });
        $listRepository->method('getTableCount')->willReturnCallback(function (TableParameters $params, TableConfiguration $config) use ($condition): int {
            $this->conditions['count'] = $condition($config);

            return 2;
        });
        $listRepository->method('getTableUnfilteredCount')->willReturnCallback(function (TableConfiguration $config) use ($condition): int {
            $this->conditions['total_count'] = $condition($config);

            return 2;
        });
        static::getContainer()->set(ListMangaRepository::class, $listRepository);

        $targets = [
            ['id' => 105398, 'seriesId' => 6, 'seriesTitle' => 'Solo Leveling', 'seriesLibraryId' => 1, 'shelfId' => null, 'shelfName' => null, 'shelfLibraryId' => null, 'volumes' => 13, 'chapters' => 0, 'books' => 0],
            ['id' => 86274, 'seriesId' => null, 'seriesTitle' => null, 'seriesLibraryId' => null, 'shelfId' => 36, 'shelfName' => 'Arifureta', 'shelfLibraryId' => 5, 'volumes' => 0, 'chapters' => 0, 'books' => 21],
        ];
        $linkRepository = $this->createStub(ListLinkRepository::class);
        $linkRepository->method('findTargets')->willReturn($targets);
        $linkRepository->method('findByEntry')->willReturnCallback(static fn (ListManga $entry): ListLink => new ListLink($entry)->setManual(true));
        static::getContainer()->set(ListLinkRepository::class, $linkRepository);

        $series = [
            6 => self::withId(new Series(MangaFixture::library(), 'Solo Leveling'), 6),
            7 => self::withId(new Series(MangaFixture::library(2, name: 'Manhwa'), 'Folder')->setTitle('Renamed'), 7),
        ];
        $seriesRepository = $this->createStub(SeriesRepository::class);
        $seriesRepository->method('findInLibraries')->willReturn(array_values($series));
        $seriesRepository->method('find')->willReturnCallback(static fn (int $id): ?Series => $series[$id] ?? null);
        static::getContainer()->set(SeriesRepository::class, $seriesRepository);
        $shelf = self::withId(new Shelf()->setName('Arifureta')->setLibrary(new Library()->setName('Light Novel')), 36);
        $shelfRepository = $this->createStub(ShelfRepository::class);
        $shelfRepository->method('findBy')->willReturn([$shelf]);
        $shelfRepository->method('find')->willReturnCallback(static fn (int $id): ?Shelf => $id === 36 ? $shelf : null);
        static::getContainer()->set(ShelfRepository::class, $shelfRepository);

        $linker = $this->createStub(ListLinker::class);
        $linker->method('choose')->willReturnCallback(function (ListManga $entry, Series|Shelf|null $target): void {
            $this->chosen = [$entry, $target];
        });
        $linker->method('link')->willReturn(['linked' => 40, 'added' => 2]);
        static::getContainer()->set(ListLinker::class, $linker);
        $this->logIn($client, $this->createUser($roles));

        return $client;
    }

    /**
     * @template T of Series|Shelf
     *
     * @param T $entity
     *
     * @return T
     */
    private static function withId(Series|Shelf $entity, int $id): Series|Shelf
    {
        new \ReflectionProperty($entity, 'id')->setValue($entity, $id);

        return $entity;
    }
}
