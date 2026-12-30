<?php

namespace App\Tests\BooksBundle\Repository;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfMetadata;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\Tests\CoreBundle\Doctrine\MemoryDriver;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The queries of the metadata of the shelves compile against the mapping, without a database, and the row of a shelf goes
 * with it.
 */
class ShelfMetadataRepositoryTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    public function testTheShelvesToRefresh(): void
    {
        $repository = new ShelfMetadataRepository($this->recordingRegistry(ShelfMetadata::class));
        $repository->findShelfIds(new Library());
        $repository->findShelfIds(new Library(), 5);
        $repository->findUntriedIds(new Library());

        $this->assertCount(3, $this->recordedDql);
        foreach ($this->recordedDql as $dql) {
            $this->assertStringContainsString('s.library = :library AND s.missing = :missing', $dql, 'Not the ones whose folder is gone');
            $this->assertStringEndsWith('ORDER BY s.name ASC', $dql);
            $this->assertCompiles($dql);
        }
        $this->assertStringNotContainsString(':id', $this->recordedDql[0]);
        $this->assertStringContainsString('s.id = :id', $this->recordedDql[1]);
        $this->assertStringContainsString('s.mangabakaId IS NULL AND m.matchTried IS NULL', $this->recordedDql[2]);
    }

    public function testTheShelvesOfALibraryWithTheirSeries(): void
    {
        new ShelfRepository($this->recordingRegistry(Shelf::class))->findWithSeries(new Library());

        $this->assertCount(2, $this->recordedDql);
        foreach (['s.parts', 's.series'] as $index => $rows) {
            $this->assertStringStartsWith('SELECT s, r', $this->recordedDql[$index]);
            $this->assertStringContainsString("LEFT JOIN $rows r", $this->recordedDql[$index]);
            $this->assertStringEndsWith('ORDER BY s.name ASC', $this->recordedDql[$index]);
            $this->assertCompiles($this->recordedDql[$index]);
        }
    }

    public function testTheTranslationGroups(): void
    {
        new ShelfRepository($this->recordingRegistry(Shelf::class))->findTranslationGroups();

        $this->assertStringStartsWith('SELECT DISTINCT s.translationGroup', $this->recordedDql[0]);
        $this->assertCompiles($this->recordedDql[0]);
    }

    public function testAShelfIsReadAgainWithItsMetadata(): void
    {
        $asked = [];
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn(new ClassMetadata(ShelfMetadata::class));
        $entityManager->method('createQuery')->willReturnCallback(function (string $dql) use (&$asked): Query {
            $query = $this->createStub(Query::class);
            $query->method('setParameter')->willReturnSelf();
            $query->method('setHint')->willReturnCallback(function (string $name, mixed $value) use (&$asked, $dql, $query): Query {
                $asked[] = [$dql, $name, $value];

                return $query;
            });
            $query->method('getResult')->willReturnCallback(static fn (): array => str_contains($dql, Shelf::class . ' s') ? [new Shelf()] : []);

            return $query;
        });
        $registry = $this->createConfiguredStub(ManagerRegistry::class, ['getManagerForClass' => $entityManager]);

        $this->assertTrue(new ShelfMetadataRepository($registry)->reload(new Shelf()), 'A shelf without metadata is still there');

        $this->assertCount(3, $asked, 'With the ones of its sub-folders');
        foreach ($asked as [$dql, $hint, $value]) {
            $this->assertSame([Query::HINT_REFRESH, true], [$hint, $value]);
            $this->assertCompiles($dql);
        }
    }

    public function testTheRowOfAShelf(): void
    {
        $real = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $real->getClassMetadata(ShelfMetadata::class);
        $this->assertSame(['shelf'], $metadata->identifier);
        $this->assertSame('CASCADE', $metadata->getAssociationMapping('shelf')->joinColumns[0]->onDelete);

        $driver = new MemoryDriver(['book_shelf' => []], []);
        $entityManager = new EntityManager(new Connection([], $driver), $real->getConfiguration());
        $repository = new ShelfMetadataRepository($this->createConfiguredStub(ManagerRegistry::class, ['getManagerForClass' => $entityManager]));
        $entityManager->persist($shelf = new Shelf()->setName('Saga')->setPath('/Saga'));
        $entityManager->flush();

        $row = $repository->findOrNew($shelf);
        $this->assertSame($row, $repository->findOrNew($shelf), 'Also before it is saved');
        $entityManager->flush();

        $this->assertSame($row, $repository->findOrNew($shelf));
        $this->assertSame([[$shelf->getId(), '[]', 'page', 0]], array_map(static fn (array $row): array => [$row['shelf_id'], $row['locked_fields'], $row['cover_source'], $row['match_manual']], array_values($driver->rows['book_shelf_metadata'])));
    }

    private function assertCompiles(string $dql): void
    {
        ['sql' => $sql, 'deprecations' => $deprecations] = $this->compileDql($dql);
        $this->assertStringStartsWith('SELECT', $sql);
        $this->assertSame([], $deprecations, $dql);
    }
}
