<?php

namespace App\Tests\CoreBundle\Model\StandardTable;

use App\AnimeBundle\Entity\SeasonFolder;
use App\CoreBundle\Exception\UnknownTableColumnException;
use App\CoreBundle\Model\StandardTable\TableConfiguration;
use App\CoreBundle\Model\StandardTable\TableParameters;
use App\CoreBundle\Model\StandardTable\TableRepositoryTrait;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A table filters and sorts only by the columns of its configuration.
 */
class TableRepositoryColumnNamesTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    private function dqlWithParameters(TableParameters $params): string
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getExpressionBuilder')->willReturn(new Expr());
        $qb = (new QueryBuilder($entityManager))
            ->select('e')
            ->from(SeasonFolder::class, 'e');

        $repository = new class {
            use TableRepositoryTrait {
                applyConfiguredFilters as public;
                applyConfiguredSorter as public;
            }
        };
        $config = new TableConfiguration(
            rootEntityClass: SeasonFolder::class,
            fieldMappings: ['id' => 'e.id', 'episode_offset' => 'e.episodeOffset'],
        );
        $repository->applyConfiguredFilters($qb, $params, $config);
        $repository->applyConfiguredSorter($qb, $params, $config);

        return $qb->getDQL();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownColumns(): iterable
    {
        yield 'more than a name' => ['id) OR (e.id'];
        yield 'a DQL path' => ['e.id'];
        yield 'a property that the table does not show' => ['tracker'];
    }

    #[DataProvider('unknownColumns')]
    public function testAFilterOnAnUnknownColumnIsRefused(string $column): void
    {
        $this->expectException(UnknownTableColumnException::class);

        $this->dqlWithParameters(new TableParameters()->setFilters([$column => [['operator' => 'exact', 'value' => '1']]]));
    }

    #[DataProvider('unknownColumns')]
    public function testASorterOnAnUnknownColumnIsRefused(string $column): void
    {
        $this->expectException(UnknownTableColumnException::class);

        $this->dqlWithParameters(new TableParameters()->setSorterField($column)->setSorterOrder('ascend'));
    }

    public function testTheColumnsOfTheConfigurationFilterAndSort(): void
    {
        $dql = $this->dqlWithParameters(new TableParameters()
            ->setFilters(['episode_offset' => [['operator' => 'gte', 'value' => '12']]])
            ->setSorterField('episode_offset')
            ->setSorterOrder('descend'));

        $this->assertStringContainsString('WHERE e.episodeOffset >= :episode_offset_', $dql);
        $this->assertStringEndsWith('ORDER BY e.episodeOffset DESC', $dql);
        $this->assertStringContainsString('ORDER BY', $this->compileDql($dql)['sql']);
    }
}
