<?php

namespace App\Tests\CoreBundle\Model\StandardTable;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\SeasonFolder;
use App\CoreBundle\Model\StandardTable\TableConfiguration;
use App\CoreBundle\Model\StandardTable\TableParameters;
use App\CoreBundle\Model\StandardTable\TableRepositoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The filters and the order of a StandardTable as DQL, read with the real mappings (no database).
 */
class TableRepositoryQueryTest extends KernelTestCase
{
    private const array COLUMNS = ['id' => 'e.id', 'folder' => 'e.folder', 'episode_offset' => 'e.episodeOffset'];

    private function query(TableParameters $params, ?TableConfiguration $config = null): QueryBuilder
    {
        self::bootKernel();
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $config ??= new TableConfiguration(rootEntityClass: SeasonFolder::class, fieldMappings: self::COLUMNS);

        $repository = new class {
            use TableRepositoryTrait {
                applyConfiguredFilters as public;
                applyConfiguredSorter as public;
            }
        };
        $qb = $entityManager->createQueryBuilder()->select('e')->from($config->getRootEntityClass(), 'e');
        $repository->applyConfiguredFilters($qb, $params, $config);
        $repository->applyConfiguredSorter($qb, $params, $config);
        // Parses with the real mappings, or throws. Not the SQL: a text literal would connect to the database
        $entityManager->createQuery($qb->getDQL())->getAST();

        return $qb;
    }

    private function where(string $column, string $operator, mixed $value, ?TableConfiguration $config = null): string
    {
        $qb = $this->query(new TableParameters()->setFilters([$column => [['operator' => $operator, 'value' => $value]]]), $config);

        return (string) preg_replace('/:\w+/', ':p', (string) $qb->getDQLPart('where'));
    }

    /**
     * @return iterable<string, array{?string, ?string, list<string>}>
     */
    public static function orders(): iterable
    {
        yield 'a column that is not unique' => ['episode_offset', 'descend', ['e.episodeOffset DESC', 'e.id DESC', 'e.tracker DESC']];
        yield 'a column of the primary key' => ['id', 'ascend', ['e.id ASC', 'e.tracker ASC']];
        yield 'no sorter' => [null, null, ['e.id ASC', 'e.tracker ASC']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('orders')]
    public function testThePrimaryKeyCompletesTheOrder(?string $field, ?string $order, array $expected): void
    {
        $qb = $this->query(new TableParameters()->setSorterField($field)->setSorterOrder($order));

        $this->assertSame($expected, array_map(strval(...), $qb->getDQLPart('orderBy')));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function texts(): iterable
    {
        yield 'contains' => ['like', 'LOWER(e.folder) LIKE :p', '%50\% a\_b\\\\%'];
        yield 'starts with' => ['startsWith', 'LOWER(e.folder) LIKE :p', '50\% a\_b\\\\%'];
        yield 'ends with' => ['endsWith', 'LOWER(e.folder) LIKE :p', '%50\% a\_b\\\\'];
        yield 'does not contain' => ['notLike', 'LOWER(e.folder) NOT LIKE :p OR e.folder IS NULL', '%50\% a\_b\\\\%'];
        yield 'not equals' => ['neq', 'e.folder <> :p OR e.folder IS NULL', '50% A_b\\'];
    }

    #[DataProvider('texts')]
    public function testATextIsSearchedAsItIsWritten(string $operator, string $where, string $parameter): void
    {
        $qb = $this->query(new TableParameters()->setFilters(['folder' => [['operator' => $operator, 'value' => '50% A_b\\']]]));

        $this->assertSame($where, $this->where('folder', $operator, '50% A_b\\'));
        $this->assertSame([$parameter], $qb->getParameters()->map(static fn (Parameter $p): mixed => $p->getValue())->getValues());
    }

    public function testAnAlternativeStaysInsideItsRule(): void
    {
        $qb = $this->query(new TableParameters()->setFilters(['folder' => [
            ['operator' => 'neq', 'value' => 'a'],
            ['operator' => 'like', 'value' => 'b'],
        ]]));

        $this->assertMatchesRegularExpression("/^\\(e\\.folder <> :\\w+ OR e\\.folder IS NULL\\) AND LOWER\\(e\\.folder\\) LIKE :\\w+$/", (string) $qb->getDQLPart('where'));
    }

    public function testAColumnCanBeFilteredByAnotherExpression(): void
    {
        $config = new TableConfiguration(
            rootEntityClass: EpisodeDownload::class,
            fieldMappings: ['episode' => 'e.episode'],
            filterMappings: ['episode' => "NULLIF(CASE WHEN e.episode LIKE '0%' OR e.episode + 0 <> 0 THEN e.episode + 0 ELSE -1 END, -1)"],
        );

        $this->assertStringEndsWith('ELSE -1 END, -1) >= :p', $this->where('episode', 'gte', '12', $config));
        $this->assertStringEndsWith('ELSE -1 END, -1) IS NULL', $this->where('episode', 'neq', '12', $config));
    }
}
