<?php

namespace App\Tests\MangaBundle;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\ProgressRepository;
use App\MangaBundle\Repository\SeriesRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The tables of the bundle in memory, for a TestCase: the suite runs without a database.
 */
trait MangaDatabaseTrait
{
    /** @var array<int, Library> by id */
    private array $libraries = [];

    /** @var array<int, Series> by id */
    private array $series = [];

    /** @var array<int, Part> by id */
    private array $parts = [];

    /** @var array<int, Progress> by the id of the part: there is one user */
    private array $progress = [];

    private int $flushes = 0;

    /** After clear() a library must be read again: Doctrine refuses a new series of one that is not managed */
    private bool $librariesManaged = true;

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
        $entityManager->method('remove')->willReturnCallback(function (Progress $progress): void {
            unset($this->progress[$progress->getPart()->getId()]);
        });
        $entityManager->method('flush')->willReturnCallback(function (): void {
            ++$this->flushes;
        });

        return $entityManager;
    }

    private function save(object $entity): void
    {
        if ($entity instanceof Progress) {
            $this->progress[$entity->getPart()->getId()] = $entity;

            return;
        }
        self::assertTrue($this->librariesManaged, 'The library of a new series is not managed');
        $id = count($this->series) + count($this->parts) + 1;
        new \ReflectionProperty($entity, 'id')->setValue($entity, $id);
        $entity instanceof Series ? $this->series[$id] = $entity : $this->parts[$id] = $entity;
    }

    /**
     * @param array<int, array{lastRead?: string}> $statistics by the id of the series
     */
    private function seriesRepository(array $statistics = []): SeriesRepository
    {
        $repository = $this->createStub(SeriesRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?Series => $this->series[$id] ?? null);
        $repository->method('statistics')->willReturn($statistics);
        $repository->method('lastVolumes')->willReturnCallback(function (array $ids): array {
            $last = [];
            foreach ($this->parts as $part) {
                $id = $part->getSeries()->getId();
                if (in_array($id, $ids, true) && !$part->isMissing() && $part->getKind() === PartKind::Volume && $part->getNumber() !== null) {
                    $last[$id] = max($last[$id] ?? 0, $part->getNumber());
                }
            }

            return $last;
        });
        $repository->method('findOneBy')->willReturnCallback(fn (array $criteria): ?Series => array_find($this->series, static fn (Series $series): bool => $series->getLibrary() === $criteria['library'] && $series->getPath() === $criteria['path']));
        $repository->method('findBy')->willReturnCallback(fn (array $criteria): array => array_values(array_filter($this->series, static fn (Series $series): bool => $series->getLibrary() === $criteria['library'] && $series->isMissing() === $criteria['missing'])));
        $repository->method('findInLibraries')->willReturnCallback(fn (): array => array_values(array_filter($this->series, static fn (Series $series): bool => $series->getLibrary() !== null && !$series->isMissing())));

        return $repository;
    }

    private function partRepository(): PartRepository
    {
        $ofSeries = fn (Series $series): array => array_values(array_filter($this->parts, static fn (Part $part): bool => $part->getSeries() === $series));
        $repository = $this->createStub(PartRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?Part => $this->parts[$id] ?? null);
        $repository->method('findBy')->willReturnCallback(static fn (array $criteria): array => $ofSeries($criteria['series']));
        $repository->method('findInLibrary')->willReturnCallback(fn (Library $library, array $ids): array => array_values(array_filter(
            array_intersect_key($this->parts, array_flip($ids)),
            static fn (Part $part): bool => $part->getSeries()->getLibrary() === $library,
        )));
        $repository->method('findBySeries')->willReturnCallback(static function (Series $series) use ($ofSeries): array {
            $parts = array_filter($ofSeries($series), static fn (Part $part): bool => !$part->isMissing());
            usort($parts, static fn (Part $a, Part $b): int => $a->getPosition() <=> $b->getPosition());

            return $parts;
        });

        return $repository;
    }

    private function progressRepository(): ProgressRepository
    {
        $repository = $this->createStub(ProgressRepository::class);
        $repository->method('findByParts')->willReturnCallback(fn (User $user, array $parts): array => array_intersect_key(
            $this->progress,
            array_flip(array_map(static fn (Part $part): ?int => $part->getId(), $parts)),
        ));

        return $repository;
    }
}
