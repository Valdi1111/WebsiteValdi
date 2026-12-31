<?php

namespace App\Tests\MangaBundle;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\PartMetadata;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Entity\SeriesMetadata;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Repository\PartMetadataRepository;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\ProgressRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\MangaBundle\Service\CoverStore;
use App\MangaBundle\Service\CoverUrlGenerator;
use App\MangaBundle\Service\CoverWarmup;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\MangaScanner;
use App\MangaBundle\Service\MetadataView;
use App\MangaBundle\Service\PartCache;
use App\MangaBundle\Service\PartFinder;
use App\MangaBundle\Service\Relink\RelinkedMetadata;
use App\MangaBundle\Service\Relink\Relinker;
use App\MangaBundle\Service\RowRemover;
use App\MangaBundle\Service\ScanProgress;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The tables of the bundle in memory, for a TestCase: the suite runs without a database. As with Doctrine and MySQL, a row
 * that is removed goes with the next flush, after the others were written, and two parts of a series never have the same
 * path, not even in between.
 */
trait MangaDatabaseTrait
{
    /** @var array<int, Library> by id */
    private array $libraries = [];

    /** @var array<int, Series> by id */
    private array $series = [];

    /** @var array<int, Part> by id */
    private array $parts = [];

    /** @var array<int|string, Progress> by the id of the part, for the first user. "2'" is the one of a second user */
    private array $progress = [];

    /** @var array<int, PartMetadata> by the id of the part */
    private array $partMetadata = [];

    /** @var array<int, SeriesMetadata> by the id of the series */
    private array $seriesMetadata = [];

    /** @var list<object> until the next flush */
    private array $removed = [];

    /** @var array<int, string> the path of each part, as the last flush left it */
    private array $storedPaths = [];

    /** Thrown by the flushes, as long as it is set */
    private ?\Throwable $flushError = null;

    private int $flushes = 0;

    /** How many times the missing covers were asked for */
    private int $coverRuns = 0;
    private int $lastId = 0;

    /** After clear() a library must be read again: Doctrine refuses a new series of one that is not managed */
    private bool $librariesManaged = true;

    /** @var list<array{string, list<string>}> covers removed from the cache: path and filters */
    private array $removedCovers = [];

    private function library(int $id = 1, string $folder = '/manga'): Library
    {
        return $this->libraries[$id] ??= MangaFixture::library($id, $folder, "Library $id");
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('clear')->willReturnCallback(function (): void {
            $this->librariesManaged = false;
        });
        $entityManager->method('find')->willReturnCallback(function (string $class, int $id): ?Library {
            $this->librariesManaged = true;

            return $this->libraries[$id] ?? null;
        });
        $entityManager->method('persist')->willReturnCallback($this->save(...));
        $entityManager->method('remove')->willReturnCallback(function (object $entity): void {
            $this->removed[] = $entity;
        });
        $entityManager->method('flush')->willReturnCallback($this->flush(...));
        $entityManager->method('wrapInTransaction')->willReturnCallback(static fn (callable $work): mixed => $work());

        return $entityManager;
    }

    private function save(object $entity): void
    {
        if ($entity instanceof Progress) {
            $key = $entity->getPart()->getId();
            while (isset($this->progress[$key]) && $this->progress[$key]->getUser() !== $entity->getUser()) {
                $key .= "'";
            }
            $this->progress[$key] = $entity;

            return;
        }
        if ($entity instanceof PartMetadata) {
            $this->partMetadata[$entity->getPart()->getId()] = $entity;

            return;
        }
        if ($entity instanceof SeriesMetadata) {
            $this->seriesMetadata[$entity->getSeries()->getId()] = $entity;

            return;
        }
        self::assertTrue($this->librariesManaged, 'The library of a new series is not managed');
        $id = $this->lastId = max($this->lastId, count($this->series) + count($this->parts)) + 1;
        new \ReflectionProperty($entity, 'id')->setValue($entity, $id);
        $entity instanceof Series ? $this->series[$id] = $entity : $this->parts[$id] = $entity;
    }

    private function flush(): void
    {
        if ($this->flushError !== null) {
            throw $this->flushError;
        }
        ++$this->flushes;
        foreach ($this->parts as $id => $part) {
            if (in_array($part, $this->removed, true)) {
                continue;
            }
            $path = spl_object_id($part->getSeries()) . ' ' . $part->getPath();
            if (($this->storedPaths[$id] ?? null) !== $path) {
                self::assertNotContains($path, array_diff_key($this->storedPaths, [$id => true]), sprintf('Another part of the series still has the path "%s"', $part->getPath()));
                $this->storedPaths[$id] = $path;
            }
        }
        foreach ($this->removed as $entity) {
            $this->series = array_filter($this->series, static fn (Series $series): bool => $series !== $entity);
            $this->parts = array_filter($this->parts, static fn (Part $part): bool => $part !== $entity && $part->getSeries() !== $entity);
            $this->progress = array_filter($this->progress, fn (Progress $progress): bool => $progress !== $entity && in_array($progress->getPart(), $this->parts, true));
        }
        $this->partMetadata = array_filter(array_intersect_key($this->partMetadata, $this->parts), fn (PartMetadata $row): bool => !in_array($row, $this->removed, true));
        $this->seriesMetadata = array_filter(array_intersect_key($this->seriesMetadata, $this->series), fn (SeriesMetadata $row): bool => !in_array($row, $this->removed, true));
        $this->storedPaths = array_intersect_key($this->storedPaths, $this->parts);
        $this->removed = [];
    }

    /**
     * @param array<int, array{lastRead?: string}> $statistics by the id of the series
     */
    private function seriesRepository(array $statistics = []): SeriesRepository
    {
        $matches = static fn (Series $series, array $criteria): bool => array_all($criteria, static fn (mixed $value, string $field): bool => match ($field) {
            'library' => $series->getLibrary() === $value,
            'path' => $series->getPath() === $value,
            'plainNumber' => $series->getPlainNumber() === $value,
            'state' => in_array($series->getState(), is_array($value) ? $value : [$value], true),
        });
        $repository = $this->createStub(SeriesRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?Series => $this->series[$id] ?? null);
        $repository->method('statistics')->willReturn($statistics);
        $repository->method('volumes')->willReturnCallback(function (array $ids): array {
            $volumes = [];
            foreach ($this->parts as $part) {
                $id = $part->getSeries()->getId();
                if (in_array($id, $ids, true) && $part->getKind() === PartKind::Volume) {
                    $volumes[$id][] = ['number' => $part->getNumber(), 'state' => $part->getState(), 'path' => $part->getPath(), 'type' => $part->getType()];
                }
            }

            return $volumes;
        });
        $repository->method('findOneBy')->willReturnCallback(fn (array $criteria): ?Series => array_find($this->series, static fn (Series $series): bool => $matches($series, $criteria)));
        $repository->method('findBy')->willReturnCallback(fn (array $criteria): array => array_values(array_filter($this->series, static fn (Series $series): bool => $matches($series, $criteria))));
        $repository->method('findInLibraries')->willReturnCallback(fn (): array => array_values(array_filter($this->series, static fn (Series $series): bool => $series->isPresent())));
        $repository->method('findInLibrary')->willReturnCallback(fn (Library $library, array $ids): array => array_values(array_filter(
            array_intersect_key($this->series, array_flip($ids)),
            static fn (Series $series): bool => $series->getLibrary() === $library && $series->getState() !== DiskState::Ignored,
        )));

        return $repository;
    }

    private function partRepository(): PartRepository
    {
        $ofSeries = fn (Series $series): array => array_values(array_filter($this->parts, static fn (Part $part): bool => $part->getSeries() === $series));
        $repository = $this->createStub(PartRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?Part => $this->parts[$id] ?? null);
        $repository->method('findBy')->willReturnCallback(static fn (array $criteria): array => $ofSeries($criteria['series']));
        $repository->method('findOneBy')->willReturnCallback(static fn (array $criteria): ?Part => array_find($ofSeries($criteria['series']), static fn (Part $part): bool => $part->getPath() === $criteria['path']));
        $repository->method('findInLibrary')->willReturnCallback(fn (Library $library, array $ids): array => array_values(array_filter(
            array_intersect_key($this->parts, array_flip($ids)),
            static fn (Part $part): bool => $part->getSeries()->getLibrary() === $library && $part->getState() !== DiskState::Ignored,
        )));
        $repository->method('findBySeries')->willReturnCallback(static function (Series $series) use ($ofSeries): array {
            $parts = array_filter($ofSeries($series), static fn (Part $part): bool => $part->getState() !== DiskState::Ignored);
            usort($parts, static fn (Part $a, Part $b): int => $a->getPosition() <=> $b->getPosition());

            return $parts;
        });
        $repository->method('findPresentKeys')->willReturnCallback(fn (): array => array_values(array_map(
            static fn (Part $part): array => ['id' => $part->getId(), 'series' => $part->getSeries()->getId(), 'path' => $part->getPath(), 'type' => $part->getType(), 'kind' => $part->getKind(), 'number' => $part->getNumber()],
            array_filter($this->parts, static fn (Part $part): bool => $part->isPresent() && $part->getSeries()->isPresent()),
        )));
        $repository->method('measure')->willReturnCallback(function (array $series, array $ids): array {
            $parts = array_filter($this->parts, static fn (Part $part): bool => in_array($part->getSeries()->getId(), $series, true) || in_array($part->getId(), $ids, true));
            $in = static fn (DiskState ...$states): array => array_filter($parts, static fn (Part $part): bool => in_array($part->getState(), $states, true));

            return [
                'parts' => count($parts),
                'missing' => count($in(DiskState::Missing)),
                'size' => array_sum(array_map(static fn (Part $part): int => $part->getSize(), $in(DiskState::Present, DiskState::Ignored))),
            ];
        });

        return $repository;
    }

    /**
     * Without any metadata: the cover is the first page.
     */
    private function metadataView(CoverUrlGenerator $coverUrlGenerator): MetadataView
    {
        return new MetadataView($this->createStub(SeriesMetadataRepository::class), $this->createStub(PartMetadataRepository::class), $coverUrlGenerator);
    }

    private function progressRepository(): ProgressRepository
    {
        $repository = $this->createStub(ProgressRepository::class);
        $repository->method('findByParts')->willReturnCallback(function (User $user, array $parts): array {
            $progress = [];
            foreach ($this->progress as $row) {
                if ($row->getUser() === $user && in_array($row->getPart(), $parts, true)) {
                    $progress[$row->getPart()->getId()] = $row;
                }
            }

            return $progress;
        });
        $repository->method('findBy')->willReturnCallback(fn (array $criteria): array => array_values(array_filter($this->progress, static fn (Progress $row): bool => in_array($row->getPart(), $criteria['part'], true))));
        $repository->method('findRead')->willReturnCallback(fn (array $parts): array => array_values(array_unique(array_map(static fn (Progress $row): int => (int) $row->getPart()->getId(), array_filter($this->progress, static fn (Progress $row): bool => in_array($row->getPart(), $parts, true))))));
        $repository->method('countUsers')->willReturnCallback(fn (array $series, array $parts): int => count(array_unique(array_map(
            static fn (Progress $row): int => spl_object_id($row->getUser()),
            array_filter($this->progress, static fn (Progress $row): bool => in_array($row->getPart()->getId(), $parts, true) || in_array($row->getPart()->getSeries()->getId(), $series, true)),
        ))));

        return $repository;
    }

    /** One for each process: the suite can run twice at the same time */
    private static function coverFolder(): string
    {
        return sys_get_temp_dir() . '/manga-test-covers-' . getmypid();
    }

    private function coverStore(): CoverStore
    {
        return new CoverStore(self::coverFolder(), $this->coverCache());
    }

    private function relinkedMetadata(): RelinkedMetadata
    {
        $parts = $this->createStub(PartMetadataRepository::class);
        $parts->method('findByParts')->willReturnCallback(fn (array $ids): array => array_intersect_key($this->partMetadata, array_flip($ids)));
        $series = $this->createStub(SeriesMetadataRepository::class);
        $series->method('find')->willReturnCallback(fn (int $id): ?SeriesMetadata => $this->seriesMetadata[$id] ?? null);

        return new RelinkedMetadata($parts, $series, $this->coverStore(), $this->entityManager());
    }

    private function coverCache(): CacheManager
    {
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('remove')->willReturnCallback(function (array $paths, array $filters): void {
            self::assertNotSame([], $paths, 'It would remove every cover');
            $this->removedCovers[] = [...$paths, $filters];
        });

        return $cacheManager;
    }

    /**
     * What it removes is in $removedCovers.
     */
    private function partCache(): PartCache
    {
        return new PartCache($this->coverCache(), new ArrayAdapter(), $this->coverStore());
    }

    private function rowRemover(): RowRemover
    {
        return new RowRemover($this->partRepository(), $this->partCache(), $this->entityManager());
    }

    private function relinker(): Relinker
    {
        return new Relinker($this->progressRepository(), $this->relinkedMetadata(), $this->rowRemover(), $this->partCache(), $this->entityManager());
    }

    private function coverWarmup(): CoverWarmup
    {
        $covers = $this->createStub(CoverWarmup::class);
        $covers->method('start')->willReturnCallback(function (): void {
            ++$this->coverRuns;
        });

        return $covers;
    }

    private function scanner(ScanProgress $progress): MangaScanner
    {
        return new MangaScanner(
            new MangaFolder(),
            new PartFinder(),
            $this->seriesRepository(),
            $this->partRepository(),
            $this->progressRepository(),
            $this->entityManager(),
            $this->partCache(),
            $this->rowRemover(),
            $this->relinker(),
            $progress,
            $this->coverWarmup(),
        );
    }
}
