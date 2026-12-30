<?php

namespace App\Tests\MangaBundle;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\PartMetadata;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Entity\SeriesMetadata;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Repository\PartMetadataRepository;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\MangaBundle\Service\CoverManager;
use App\MangaBundle\Service\CoverStore;
use App\MangaBundle\Service\MetadataUpdater;
use App\MangaBundle\Service\Release\MangaBakaClient;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Service\FilterService;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The tables of the metadata in memory, the answers of MangaBaka, and a folder for the covers, for a TestCase. As
 * Doctrine does, a row that is removed goes with the next flush.
 */
trait MetadataTestTrait
{
    private MangaFixture $fixture;
    private MockClock $clock;

    /** @var array<int, Series> by id */
    private array $series = [];

    /** @var array<int, Part> by id */
    private array $parts = [];

    /** @var array<int, SeriesMetadata> by the id of the series */
    private array $seriesMetadata = [];

    /** @var array<int, PartMetadata> by the id of the part */
    private array $partMetadata = [];

    /** @var list<object> */
    private array $removed = [];

    /** @var array<string, list<MockResponse>|MockResponse> by the start of the path, or of the address of an image: the longest one counts */
    private array $answers = [];

    /** @var array<string, \Closure> what somebody else saves while MangaBaka answers, by the start of the path */
    private array $meanwhile = [];

    /** @var list<\Closure> what is in the database, but not yet in the rows that were read before */
    private array $saved = [];

    /** @var list<string> what was asked, without the address of MangaBaka */
    private array $asked = [];

    /** Whether the thumbnails of the first pages are there */
    private bool $isThumbnailMade = true;

    /** @var list<string> what LiipImagine was asked to make */
    private array $warmed = [];

    /** @var list<string> */
    private array $forgotten = [];

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        $this->clock = new MockClock('2026-12-28 12:00');
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
        parent::tearDown();
    }

    private function addSeries(int $id, string $path, ?int $mangabakaId = null): Series
    {
        $series = new Series(MangaFixture::library(1, $this->fixture->root), $path);
        new \ReflectionProperty($series, 'id')->setValue($series, $id);

        return $this->series[$id] = $series->setMangabakaId($mangabakaId);
    }

    private function addPart(int $id, Series $series, string $path, PartKind $kind = PartKind::Volume, ?float $number = null): Part
    {
        $part = new Part($series, $path, PartType::Archive)->setKind($kind)->setNumber($number);
        new \ReflectionProperty($part, 'id')->setValue($part, $id);

        return $this->parts[$id] = $part;
    }

    private function seriesRepository(): SeriesRepository
    {
        $repository = $this->createStub(SeriesRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?Series => $this->series[$id] ?? null);

        return $repository;
    }

    private function partRepository(): PartRepository
    {
        $repository = $this->createStub(PartRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?Part => $this->parts[$id] ?? null);
        $repository->method('findBySeries')->willReturnCallback(fn (Series $series): array => array_values(array_filter($this->parts, static fn (Part $part): bool => $part->getSeries() === $series)));
        $repository->method('findBy')->willReturnCallback(fn (array $criteria): array => array_values(array_intersect_key($this->parts, array_flip($criteria['id']))));
        $repository->method('findInLibrary')->willReturnCallback(fn (object $library, array $ids): array => array_values(array_intersect_key($this->parts, array_flip($ids))));

        return $repository;
    }

    private function seriesMetadataRepository(): SeriesMetadataRepository
    {
        $repository = $this->createStub(SeriesMetadataRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?SeriesMetadata => $this->seriesMetadata[$id] ?? null);
        $repository->method('findOrNew')->willReturnCallback(fn (Series $series): SeriesMetadata => $this->seriesMetadata[$series->getId()] ??= new SeriesMetadata($series));
        $repository->method('findBySeries')->willReturnCallback(fn (array $ids): array => array_intersect_key($this->seriesMetadata, array_flip($ids)));
        $repository->method('reload')->willReturnCallback(function (Series $series): bool {
            foreach (array_splice($this->saved, 0) as $change) {
                $change();
            }

            return isset($this->series[$series->getId()]);
        });

        return $repository;
    }

    private function partMetadataRepository(): PartMetadataRepository
    {
        $repository = $this->createStub(PartMetadataRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?PartMetadata => $this->partMetadata[$id] ?? null);
        $repository->method('findOrNew')->willReturnCallback(fn (Part $part): PartMetadata => $this->partMetadata[$part->getId()] ??= new PartMetadata($part));
        $repository->method('findByParts')->willReturnCallback(fn (array $ids): array => array_intersect_key($this->partMetadata, array_flip($ids)));
        $repository->method('findBySeries')->willReturnCallback(fn (Series $series): array => array_filter($this->partMetadata, static fn (PartMetadata $row): bool => $row->getPart()->getSeries() === $series));

        return $repository;
    }

    private function metadataEntityManager(): EntityManagerInterface
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(function (PartMetadata $row): void {
            $this->partMetadata[$row->getPart()->getId()] = $row;
        });
        $entityManager->method('remove')->willReturnCallback(function (PartMetadata $row): void {
            $this->removed[] = $row;
        });
        $entityManager->method('flush')->willReturnCallback(function (): void {
            foreach ($this->removed as $row) {
                unset($this->partMetadata[$row->getPart()->getId()]);
            }
            $this->removed = [];
        });

        return $entityManager;
    }

    private static function fixture(string $name): MockResponse
    {
        return new MockResponse((string) file_get_contents(__DIR__ . '/Fixtures/mangabaka/' . $name));
    }

    /**
     * An image of MangaBaka.
     */
    private static function image(string $text = 'cover'): MockResponse
    {
        return new MockResponse(MangaFixture::image($text, 72, 97), ['response_headers' => ['content-type' => 'image/jpeg']]);
    }

    private function client(): MangaBakaClient
    {
        return new MangaBakaClient(new MockHttpClient(function (string $method, string $url): MockResponse {
            $path = str_replace('https://api.mangabaka.org', '', $url);
            $this->asked[] = $path;
            foreach ($this->meanwhile as $start => $change) {
                if (str_starts_with($path, $start)) {
                    $this->saved[] = $change;
                    unset($this->meanwhile[$start]);
                }
            }
            $keys = array_filter(array_keys($this->answers), static fn (string $start): bool => str_starts_with($path, $start));
            // "/v1/series/1/works" before "/v1/series/1"
            usort($keys, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            $key = $keys[0] ?? $this->fail("A request more than expected: $path");
            if (is_array($this->answers[$key])) {
                return array_shift($this->answers[$key]) ?? $this->fail("Asked once more than expected: $path");
            }

            return clone $this->answers[$key];
        }, 'https://api.mangabaka.org'), $this->clock, new RequestStack());
    }

    private function cacheManager(): CacheManager
    {
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('getBrowserPath')->willReturnCallback(static fn (string $path, string $filter): string => "/$filter/$path");
        $cacheManager->method('isStored')->willReturnCallback(fn (): bool => $this->isThumbnailMade);
        $cacheManager->method('remove')->willReturnCallback(function (array $paths): void {
            self::assertNotSame([], array_filter($paths), 'It would remove every cover');
            array_push($this->forgotten, ...$paths);
        });

        return $cacheManager;
    }

    private function coverStore(): CoverStore
    {
        return new CoverStore($this->fixture->root . '/covers', $this->cacheManager());
    }

    private function coverManager(): CoverManager
    {
        $filterService = $this->createStub(FilterService::class);
        $filterService->method('warmUpCache')->willReturnCallback(function (string $path, string $filter): bool {
            $this->warmed[] = "$filter/$path";

            return true;
        });

        return new CoverManager($this->seriesMetadataRepository(), $this->partMetadataRepository(), $this->coverStore(), $this->client(), $this->metadataEntityManager(), $filterService, new ArrayAdapter());
    }

    private function updater(): MetadataUpdater
    {
        return new MetadataUpdater($this->client(), $this->partRepository(), $this->seriesMetadataRepository(), $this->partMetadataRepository(), $this->coverManager(), $this->coverStore(), $this->metadataEntityManager(), $this->clock);
    }

    /**
     * @return list<string> the covers that are stored, by their path
     */
    private function storedCovers(): array
    {
        $root = $this->fixture->root . '/covers/';

        return array_map(static fn (string $file): string => substr($file, strlen($root)), glob($root . '*/*/*') ?: []);
    }
}
