<?php

namespace App\Tests\BooksBundle;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfMetadata;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\BookCoverUrlGenerator;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\Metadata\CoverManager;
use App\BooksBundle\Service\Metadata\CoverStore;
use App\BooksBundle\Service\Metadata\ShelfMatcher;
use App\BooksBundle\Service\Metadata\ShelfMetadataUpdater;
use App\BooksBundle\Service\Release\NewVolumeFinder;
use App\BooksBundle\Service\Release\RanobeDbClient;
use App\BooksBundle\Service\Release\ShelfReleaseUpdater;
use App\BooksBundle\Service\Release\ShelfSeriesSorter;
use App\BooksBundle\Service\ShelfCreator;
use App\CoreBundle\Service\Metadata\MetadataMatcher;
use App\Tests\CoreBundle\MangaBakaTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Service\FilterService;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The shelves of library 3 and their metadata in memory, a folder for the covers, and the answers of RanobeDB and
 * MangaBaka, for a TestCase. The fixtures are cut down from real answers.
 */
trait ShelfMetadataTestTrait
{
    use MangaBakaTestTrait;
    use ShelfSeriesTestTrait;

    private Library $library;

    /** @var array<int, Shelf> by id */
    private array $shelves = [];

    /** @var array<int, ShelfMetadata> by the id of the shelf */
    private array $metadata = [];

    /** @var array<string, MockResponse> the answers of RanobeDB, by the start of the path */
    private array $ranobeDb = [];

    /** The folder of the stored covers */
    private string $covers;

    /** @var list<string> the images that LiipImagine was asked to make */
    private array $warmed = [];

    /** @var list<string> the paths whose images were removed */
    private array $forgotten = [];

    protected function setUp(): void
    {
        $this->covers = sys_get_temp_dir() . '/books-covers-' . bin2hex(random_bytes(6));
        $this->clock = new MockClock('2026-12-30 12:00');
        $this->library = new Library()->setName('Novels');
        new \ReflectionProperty(Library::class, 'id')->setValue($this->library, 3);
        $this->ranobeDb = [
            '/series?q=Spice%20and%20Wolf&' => new JsonMockResponse(['series' => [['id' => 677, 'title' => 'Spice and Wolf']]]),
            '/series?' => new JsonMockResponse(['series' => []]),
            '/series/677' => new MockResponse((string) file_get_contents(__DIR__ . '/Fixtures/ranobedb/series-677.json')),
            '/series/6039' => new MockResponse((string) file_get_contents(__DIR__ . '/Fixtures/ranobedb/series-6039.json')),
        ];
        $this->answers = [
            '/v1/source/anilist/39115' => self::fixture('source-anilist.json'),
            '/v1/series/84752' => self::novel(0),
            '/v1/series/85198' => self::novel(1),
            '/v1/series/search' => new JsonMockResponse(['data' => []]),
            '/v1/series/search?q=Spice' => self::fixture('search-novel.json'),
        ];
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->covers);
        parent::tearDown();
    }

    /**
     * @return array<string, mixed> a series of an answer: Spice & Wolf, or another one of its author
     */
    private static function novelRow(int $index): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../CoreBundle/Fixtures/mangabaka/search-novel.json'), true, flags: JSON_THROW_ON_ERROR)['data'][$index];
    }

    /**
     * The answer for one series: it is as in a search.
     */
    private static function novel(int $index): JsonMockResponse
    {
        return new JsonMockResponse(['data' => self::novelRow($index)]);
    }

    private function addShelf(int $id, string $folder, ?int $mangabakaId = null, ?int $ranobedbId = null): Shelf
    {
        $shelf = new Shelf()->setPath("/$folder")->setName($folder)->setLibrary($this->library)->setMangabakaId($mangabakaId)->setRanobedbId($ranobedbId);
        new \ReflectionProperty(Shelf::class, 'id')->setValue($shelf, $id);

        return $this->shelves[$id] = $shelf;
    }

    private function shelfRepository(): ShelfRepository
    {
        $repository = $this->createStub(ShelfRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?Shelf => $this->shelves[$id] ?? null);
        // As MySQL, without letter case
        $repository->method('findOneBy')->willReturnCallback(fn (array $criteria): ?Shelf => array_find($this->shelves, static fn (Shelf $shelf): bool => $shelf->getLibrary() === $criteria['library'] && strcasecmp((string) $shelf->getName(), $criteria['name']) === 0));

        return $repository;
    }

    private function metadataRepository(): ShelfMetadataRepository
    {
        $repository = $this->createStub(ShelfMetadataRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?ShelfMetadata => $this->metadata[$id] ?? null);
        $repository->method('findOrNew')->willReturnCallback(fn (Shelf $shelf): ShelfMetadata => $this->metadata[$shelf->getId()] ??= new ShelfMetadata($shelf));
        $repository->method('reload')->willReturnCallback(function (Shelf $shelf): bool {
            foreach (array_splice($this->saved, 0) as $change) {
                $change();
            }

            return isset($this->shelves[$shelf->getId()]);
        });

        return $repository;
    }

    private function shelfCreator(): ShelfCreator
    {
        return new ShelfCreator($this->createStub(EntityManagerInterface::class), new BookFileLocator(), $this->createStub(BookRepository::class), $this->shelfRepository(), $this->createStub(BookCoverUrlGenerator::class));
    }

    private function matcher(): ShelfMatcher
    {
        $ranobeDb = new RanobeDbClient(new MockHttpClient(function (string $method, string $url): MockResponse {
            $path = str_replace('https://ranobedb.org/api/v0', '', $url);
            $this->saveMeanwhile($path);
            $key = array_find_key($this->ranobeDb, static fn (MockResponse $answer, string $start): bool => str_starts_with($path, $start));
            $this->assertNotNull($key, "A request more than expected: $path");

            return clone $this->ranobeDb[$key];
        }), $this->clock);
        $mangaBaka = $this->client();

        return new ShelfMatcher(new ShelfReleaseUpdater($ranobeDb, $this->metadataRepository(), $this->createStub(EntityManagerInterface::class)), $mangaBaka, new MetadataMatcher($mangaBaka), new ShelfSeriesSorter(new NewVolumeFinder($this->clock)));
    }

    private function cacheManager(): CacheManager
    {
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('getBrowserPath')->willReturnCallback(static fn (string $path, string $filter): string => "/$filter/$path");
        $cacheManager->method('remove')->willReturnCallback(function (array $paths, array $filters): void {
            $this->assertNotSame([], array_filter($paths), 'It would remove every cover');
            $this->assertSame(['books_thumb', 'books_cover'], $filters, 'The manga can have images with the same path');
            array_push($this->forgotten, ...$paths);
        });

        return $cacheManager;
    }

    private function coverStore(): CoverStore
    {
        return new CoverStore($this->covers, $this->cacheManager());
    }

    private function coverManager(): CoverManager
    {
        $filterService = $this->createStub(FilterService::class);
        $filterService->method('warmUpCache')->willReturnCallback(function (string $path, string $filter): bool {
            $this->warmed[] = "$filter/$path";

            return true;
        });

        return new CoverManager($this->metadataRepository(), $this->coverStore(), $this->client(), $this->createStub(EntityManagerInterface::class), $filterService, new ArrayAdapter());
    }

    /**
     * @return list<string> the covers that are stored, by their path
     */
    private function storedCovers(): array
    {
        return array_map(fn (string $file): string => substr($file, strlen($this->covers) + 1), glob($this->covers . '/*/*/*') ?: []);
    }

    /**
     * @param ?\Closure $flush what happens when a shelf is saved
     */
    private function updater(?\Closure $flush = null): ShelfMetadataUpdater
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        if ($flush !== null) {
            $entityManager->method('flush')->willReturnCallback($flush);
        }

        return new ShelfMetadataUpdater($this->client(), $this->metadataRepository(), $this->shelfCreator(), $this->coverStore(), $entityManager, $this->clock);
    }
}
