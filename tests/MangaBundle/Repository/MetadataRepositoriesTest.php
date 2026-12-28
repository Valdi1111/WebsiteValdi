<?php

namespace App\Tests\MangaBundle\Repository;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\PartMetadata;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Entity\SeriesMetadata;
use App\MangaBundle\Repository\PartMetadataRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use App\Tests\MangaBundle\MangaFixture;
use Doctrine\DBAL\Cache\ArrayResult;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQL84Platform;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The queries of the metadata compile against the mapping, without a database and without Doctrine deprecations.
 */
class MetadataRepositoriesTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    public function testTheSeriesToRefresh(): void
    {
        $repository = new SeriesMetadataRepository($this->recordingRegistry(SeriesMetadata::class));
        $repository->findSeriesIds(MangaFixture::library());
        $repository->findSeriesIds(MangaFixture::library(), [1, 2]);
        $repository->findUntriedSeriesIds(MangaFixture::library());

        $this->assertCount(3, $this->recordedDql);
        foreach ($this->recordedDql as $dql) {
            $this->assertStringContainsString('s.library = :library', $dql);
            $this->assertStringContainsString('s.state = :state', $dql);
            $this->assertCompiles($dql);
        }
        $this->assertStringNotContainsString(':ids', $this->recordedDql[0]);
        $this->assertStringContainsString('m.matchTried IS NULL', $this->recordedDql[2]);
    }

    public function testTheTriesToForget(): void
    {
        new SeriesMetadataRepository($this->recordingRegistry(SeriesMetadata::class))->forgetTries(MangaFixture::library());

        ['sql' => $sql, 'deprecations' => $deprecations] = $this->compileDql($this->recordedDql[0]);
        $this->assertSame([], $deprecations);
        $this->assertStringStartsWith('UPDATE manga_series_metadata SET match_tried = NULL WHERE match_manual = 0', $sql);
        $this->assertStringContainsString('s.library = :library AND s.mangabakaId IS NULL', $this->recordedDql[0]);
    }

    public function testThePartsOfASeries(): void
    {
        new PartMetadataRepository($this->recordingRegistry(PartMetadata::class))->findBySeries(new Series(MangaFixture::library(), 'A'));

        $this->assertCompiles($this->recordedDql[0]);
    }

    /**
     * With the real entity manager, on a connection that answers with the rows of $tables: the rows read before get what
     * others saved, and only what changes after that is written.
     */
    public function testARowIsReadAgain(): void
    {
        $tables = [
            'manga_series' => [['id' => 5, 'path' => 'A', 'title' => 'A', 'state' => 'present', 'library_id' => 3, 'mangabaka_id' => 7]],
            'manga_series_metadata' => [['series_id' => 5, 'description' => 'Old', 'locked_fields' => '[]', 'cover_source' => 'page']],
            'manga_part' => [['id' => 11, 'series_id' => 5, 'path' => 'v01.cbz', 'number' => 1, 'kind' => 'volume', 'type' => 'archive', 'state' => 'present']],
            'manga_part_metadata' => [],
        ];
        $entityManager = $this->entityManagerOn($tables);
        $registry = $this->createConfiguredStub(ManagerRegistry::class, ['getManagerForClass' => $entityManager]);
        $repository = new SeriesMetadataRepository($registry);
        $series = $entityManager->find(Series::class, 5);
        $part = $entityManager->find(Part::class, 11);
        $metadata = $repository->find(5);
        $this->assertSame(['Old', 1.0], [$metadata->getDescription(), $part->getNumber()]);

        $tables['manga_series'][0] = ['title' => 'Mine', 'mangabaka_id' => 8] + $tables['manga_series'][0];
        $tables['manga_series_metadata'][0] = ['description' => 'Mine', 'locked_fields' => '["description"]'] + $tables['manga_series_metadata'][0];
        $tables['manga_part'][0]['number'] = 2;
        $tables['manga_part_metadata'][] = ['part_id' => 11, 'description' => 'New', 'locked_fields' => '["description"]', 'cover_source' => 'page'];

        $this->assertTrue($repository->reload($series));

        $this->assertSame(['Mine', 8, 'Mine', true, 2.0], [$series->getTitle(), $series->getMangabakaId(), $metadata->getDescription(), $metadata->isLocked('description'), $part->getNumber()]);
        $this->assertSame($metadata, $repository->findOrNew($series), 'The same object');
        $this->assertSame('New', new PartMetadataRepository($registry)->findByParts([11])[11]->getDescription());
        $metadata->unlock('description');
        $entityManager->getUnitOfWork()->computeChangeSets();
        $this->assertSame(['lockedFields'], array_keys($entityManager->getUnitOfWork()->getEntityChangeSet($metadata)));
        $this->assertSame([[], []], [$entityManager->getUnitOfWork()->getEntityChangeSet($series), $entityManager->getUnitOfWork()->getEntityChangeSet($part)]);

        $tables['manga_series'] = [];
        $this->assertFalse($repository->reload($series), 'Deleted meanwhile');
    }

    /**
     * Each row goes with its series or its part, and has the same id.
     */
    public function testTheKeys(): void
    {
        foreach ([SeriesMetadata::class => 'series', PartMetadata::class => 'part'] as $class => $field) {
            $metadata = static::getContainer()->get(EntityManagerInterface::class)->getClassMetadata($class);

            $this->assertSame([$field], $metadata->identifier);
            $this->assertSame('CASCADE', $metadata->getAssociationMapping($field)->joinColumns[0]->onDelete);
        }
    }

    /**
     * Every query gets all the rows of the table it reads from: there is one series.
     *
     * @param array<string, list<array<string, mixed>>> $tables
     */
    private function entityManagerOn(array &$tables): EntityManagerInterface
    {
        $real = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQL84Platform());
        // It has the types of the columns
        $connection->method('getConfiguration')->willReturn($real->getConnection()->getConfiguration());
        $connection->method('executeQuery')->willReturnCallback(static function (string $sql) use (&$tables, $connection): Result {
            preg_match('/ FROM (\w+)/', $sql, $from);
            // "m0_.series_id AS series_id_1"
            preg_match_all('/\w+\.(\w+) AS (\w+)/', strstr($sql, ' FROM ', true), $columns);
            $rows = array_map(static fn (array $row): array => array_map(static fn (string $column): mixed => $row[$column] ?? (in_array($column, ['authors', 'artists', 'genres'], true) ? '[]' : null), $columns[1]), $tables[$from[1]]);

            return new Result(new ArrayResult($columns[2], $rows), $connection);
        });

        return new EntityManager($connection, $real->getConfiguration());
    }

    private function assertCompiles(string $dql): void
    {
        ['sql' => $sql, 'deprecations' => $deprecations] = $this->compileDql($dql);
        $this->assertStringStartsWith('SELECT', $sql);
        $this->assertSame([], $deprecations, $dql);
    }
}
