<?php

namespace App\Tests\MangaBundle\Service\Relink;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\PartMetadata;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Entity\SeriesMetadata;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Repository\PartMetadataRepository;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\ProgressRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\MangaBundle\Service\CoverStore;
use App\MangaBundle\Service\CoverWarmup;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\MangaScanner;
use App\MangaBundle\Service\PartCache;
use App\MangaBundle\Service\PartFinder;
use App\MangaBundle\Service\Relink\RelinkedMetadata;
use App\MangaBundle\Service\Relink\Relinker;
use App\MangaBundle\Service\Relink\SeriesRelinker;
use App\MangaBundle\Service\RowRemover;
use App\MangaBundle\Service\ScanProgress;
use App\Tests\CoreBundle\Doctrine\MemoryDriver;
use App\Tests\MangaBundle\MangaFixture;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * What the unit of work of Doctrine writes when rows change place. It inserts, then updates, then deletes: a file cannot
 * take the path of a row that goes in the same flush. And it refuses to go on with a row whose parent it has deleted. The
 * other tests have the tables in arrays, and would not see it.
 */
class RelinkOrderTest extends KernelTestCase
{
    private MangaFixture $fixture;
    private MemoryDriver $driver;
    private EntityManager $entityManager;
    private Library $library;
    private User $user;

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        $this->driver = new MemoryDriver([
            'manga_series' => [['library_id', 'path']],
            'manga_part' => [['series_id', 'path']],
            'manga_progress' => [['part_id', 'user_id']],
            'manga_part_metadata' => [['part_id']],
            'manga_series_metadata' => [['series_id']],
        ], [
            'manga_series' => ['series_id', ['manga_part', 'manga_series_metadata']],
            'manga_part' => ['part_id', ['manga_progress', 'manga_part_metadata']],
        ]);
        $this->entityManager = new EntityManager(new Connection([], $this->driver), static::getContainer()->get('doctrine')->getManager()->getConfiguration());
        $this->entityManager->persist($this->library = new Library('Manga', $this->fixture->root));
        $this->entityManager->persist($this->user = new User()->setEmail('a@example.org')->setPassword('x'));
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
        parent::tearDown();
    }

    public function testAFormatThatChangedAfterBothWereThere(): void
    {
        $series = $this->series('A', ['Chapter 1.zip' => 5, 'Chapter 1.cbz' => null, 'Chapter 2.zip' => 6, 'Chapter 3' => null]);
        $ids = array_column($this->rows('manga_part', 'id'), 0);
        foreach (['Chapter 1.cbz', 'Chapter 2.cbz', 'Chapter 3.zip'] as $name) {
            $this->fixture->archive("A/$name", ['1.jpg', '2.jpg']);
        }

        $this->scanner()->refresh($this->library, ['A']);
        // An admin goes on in the same request
        $series->setTitle('Another flush');
        $this->entityManager->flush();

        $this->assertSame([[$ids[0], 'Chapter 1.cbz'], [$ids[2], 'Chapter 2.cbz'], [$ids[3], 'Chapter 3.zip']], $this->rows('manga_part', 'id', 'path'));
        $this->assertSame([[$ids[0], 2], [$ids[2], 2]], $this->rows('manga_progress', 'part_id', 'page'));
    }

    public function testASeriesInAnotherLibrary(): void
    {
        $gone = $this->series('Old', ['Chapter 1.zip' => 1, 'Chapter 2.zip' => 2, 'Chapter 3.zip' => 1, 'Chapter 4.zip' => 1], DiskState::Missing);
        $old = $this->library;
        $this->entityManager->persist($this->library = new Library('Another one', $this->fixture->root));
        $new = $this->series('New', ['Chapter 1.zip' => 2, 'Chapter 2.cbz' => null, 'Ch. 3.zip' => 1, 'Chapter 5.zip' => 1]);
        foreach (['Chapter 1.zip', 'Chapter 2.cbz', 'Ch. 3.zip', 'Chapter 5.zip'] as $name) {
            $this->fixture->archive("New/$name", ['1.jpg', '2.jpg']);
        }
        $progress = new ScanProgress(new ArrayAdapter());
        $relinker = new SeriesRelinker($this->seriesRepository(), $this->partRepository(), $this->relinker(), $this->relinkedMetadata(), $this->rowRemover(), $this->scanner(), $progress, $this->entityManager);
        $ids = [$gone->getId(), $new->getId()];

        $relinker->relinkSeries($gone, $ids[1]);
        $gone->setTitle('Another flush');
        $this->entityManager->flush();

        $this->assertNotSame($old->getId(), $this->library->getId());
        $this->assertSame([[$ids[0], $this->library->getId(), 'New', 'present']], $this->rows('manga_series', 'id', 'library_id', 'path', 'state'));
        $this->assertSame([
            [$ids[0], 'Ch. 3.zip', 'present'], [$ids[0], 'Chapter 1.zip', 'present'], [$ids[0], 'Chapter 2.cbz', 'present'], [$ids[0], 'Chapter 4.zip', 'missing'], [$ids[0], 'Chapter 5.zip', 'present'],
        ], $this->rows('manga_part', 'series_id', 'path', 'state'));
        $this->assertCount(5, $this->rows('manga_progress', 'part_id'));
    }

    public function testTheMetadataOfRowsThatBecomeOne(): void
    {
        $gone = $this->series('Old', ['Chapter 1.zip' => 1, 'Chapter 2.zip' => null], DiskState::Missing);
        $new = $this->series('New', ['Chapter 1.zip' => null, 'Chapter 2.zip' => 1, 'Chapter 3.zip' => null]);
        $this->entityManager->persist(new SeriesMetadata($gone)->edit('Old', [], [], [], null, null));
        $this->entityManager->persist(new SeriesMetadata($new->setMangabakaId(6))->edit(null, ['New'], [], [], null, null));
        foreach ($this->partRepository()->findBy(['series' => $gone]) as $part) {
            $part->getNumber() === 1.0 && $this->entityManager->persist(new PartMetadata($part)->edit('Old 1', null));
        }
        foreach ($this->partRepository()->findBy(['series' => $new]) as $part) {
            $this->entityManager->persist(new PartMetadata($part)->edit('New ' . $part->getNumber(), '2026-01-02'));
        }
        $this->entityManager->flush();
        foreach ([1, 2, 3] as $number) {
            $this->fixture->archive("New/Chapter $number.zip", ['1.jpg', '2.jpg']);
        }

        new SeriesRelinker($this->seriesRepository(), $this->partRepository(), $this->relinker(), $this->relinkedMetadata(), $this->rowRemover(), $this->scanner(), new ScanProgress(new ArrayAdapter()), $this->entityManager)->relinkSeries($gone, $new->getId());
        $gone->setTitle('Another flush');
        $this->entityManager->flush();

        $this->assertSame([[$gone->getId(), 'Old', '["New"]']], $this->rows('manga_series_metadata', 'series_id', 'description', 'authors'));
        $this->assertSame(['New 2', 'New 3', 'Old 1'], array_column($this->rows('manga_part_metadata', 'description'), 0));
        $this->assertSame(array_column($this->rows('manga_part', 'id'), 0), array_column($this->rows('manga_part_metadata', 'part_id'), 0));
        $this->assertSame([[6]], $this->rows('manga_series', 'mangabaka_id'));
    }

    public function testRemovingASeriesAndGoingOn(): void
    {
        $series = $this->series('A', ['Chapter 1.zip' => null, 'Chapter 2.zip' => null]);
        $other = $this->series('B', ['Chapter 1.zip' => null]);

        $this->rowRemover()->removeSeries($series);
        $this->entityManager->flush();
        $other->setTitle('Another flush');
        $this->rowRemover()->removeParts($this->partRepository()->findBy(['series' => $other]));
        $this->entityManager->flush();
        $other->setTitle('And another one');
        $this->entityManager->flush();

        $this->assertSame([['And another one']], $this->rows('manga_series', 'title'));
        $this->assertSame([], $this->rows('manga_part', 'id'));
    }

    /**
     * @param array<string, ?int> $parts the page of the user in each one, by path
     */
    private function series(string $path, array $parts, DiskState $state = DiskState::Present): Series
    {
        $this->entityManager->persist($series = new Series($this->library, $path)->setState($state));
        foreach ($parts as $name => $page) {
            $part = new Part($series, $name, str_contains($name, '.') ? PartType::Archive : PartType::Folder)->setState($state)->setContent(9, 1, 1);
            $part->setNumber((float) preg_replace('/\D/', '', $name));
            $this->entityManager->persist($part);
            if ($page !== null) {
                $this->entityManager->persist(new Progress($part, $this->user)->read($page));
            }
        }
        $this->entityManager->flush();

        return $series;
    }

    /**
     * @return list<list<mixed>> sorted
     */
    private function rows(string $table, string ...$columns): array
    {
        $rows = array_map(static fn (array $row): array => array_map(static fn (string $column): mixed => $row[$column], $columns), array_values($this->driver->rows[$table] ?? []));
        sort($rows);

        return $rows;
    }

    /**
     * What a query finds: the rows of the last flush.
     *
     * @template T of object
     *
     * @param class-string<T>   $class
     * @param callable(T): bool $matches
     *
     * @return list<T>
     */
    private function managed(string $class, callable $matches): array
    {
        return array_values(array_filter($this->entityManager->getUnitOfWork()->getIdentityMap()[$class] ?? [], $matches));
    }

    private function seriesRepository(): SeriesRepository
    {
        $repository = $this->createStub(SeriesRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?Series => $this->managed(Series::class, static fn (Series $series): bool => $series->getId() === $id)[0] ?? null);
        $repository->method('findOneBy')->willReturnCallback(fn (array $criteria): ?Series => $this->managed(Series::class, static fn (Series $series): bool => $series->getPath() === $criteria['path'])[0] ?? null);

        return $repository;
    }

    private function partRepository(): PartRepository
    {
        $repository = $this->createStub(PartRepository::class);
        $repository->method('findBy')->willReturnCallback(fn (array $criteria): array => $this->managed(Part::class, static fn (Part $part): bool => $part->getSeries() === $criteria['series']));

        return $repository;
    }

    private function rowRemover(): RowRemover
    {
        return new RowRemover($this->partRepository(), $this->partCache(), $this->entityManager);
    }

    private function partCache(): PartCache
    {
        $cacheManager = $this->createStub(CacheManager::class);

        return new PartCache($cacheManager, new ArrayAdapter(), new CoverStore($this->fixture->root . '/covers', $cacheManager));
    }

    private function relinkedMetadata(): RelinkedMetadata
    {
        $parts = $this->createStub(PartMetadataRepository::class);
        $parts->method('findByParts')->willReturnCallback(function (array $ids): array {
            $rows = $this->managed(PartMetadata::class, static fn (PartMetadata $row): bool => in_array($row->getPart()->getId(), $ids, true));

            return array_combine(array_map(static fn (PartMetadata $row): int => (int) $row->getPart()->getId(), $rows), $rows);
        });
        $series = $this->createStub(SeriesMetadataRepository::class);
        $series->method('find')->willReturnCallback(fn (int $id): ?SeriesMetadata => $this->managed(SeriesMetadata::class, static fn (SeriesMetadata $row): bool => $row->getSeries()->getId() === $id)[0] ?? null);

        return new RelinkedMetadata($parts, $series, new CoverStore($this->fixture->root . '/covers', $this->createStub(CacheManager::class)), $this->entityManager);
    }

    private function relinker(): Relinker
    {
        $repository = $this->createStub(ProgressRepository::class);
        $repository->method('findBy')->willReturnCallback(fn (array $criteria): array => $this->managed(Progress::class, static fn (Progress $row): bool => in_array($row->getPart(), $criteria['part'], true)));

        return new Relinker($repository, $this->relinkedMetadata(), $this->rowRemover(), $this->partCache(), $this->entityManager);
    }

    private function scanner(): MangaScanner
    {
        return new MangaScanner(new MangaFolder(), new PartFinder(), $this->seriesRepository(), $this->partRepository(), $this->createStub(ProgressRepository::class), $this->entityManager, $this->partCache(), $this->rowRemover(), $this->relinker(), new ScanProgress(new ArrayAdapter()), $this->createStub(CoverWarmup::class));
    }
}
