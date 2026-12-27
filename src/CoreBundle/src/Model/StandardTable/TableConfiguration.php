<?php

namespace App\CoreBundle\Model\StandardTable;

use App\CoreBundle\Exception\UnknownTableColumnException;
use Doctrine\ORM\QueryBuilder;

/**
 * Encapsulates table query metadata, projection mappings, relationship joins,
 * eager fetch joins, custom query modifiers, and post-query row transformers.
 */
class TableConfiguration
{
    /**
     * @var null|callable(array<string, mixed>, object): array<string, mixed>
     */
    private $rowTransformer = null;

    /**
     * @var null|callable(QueryBuilder, string): void
     */
    private $queryModifier = null;

    /**
     * @param string $rootEntityClass The FQCN of the root entity (e.g. EpisodeDownload::class)
     * @param string $rootAlias The root alias used in DQL queries (default: 'e')
     * @param array<string, string> $fieldMappings Map of [ 'frontendDataIndex' => 'dql.targetProperty' ], the only columns the table can filter and sort by
     * @param array<string|int, string|TableJoin> $joins List of TableJoin instances or map of [ 'joinAlias' => 'targetRelation' ] (e.g. ['s' => 'e.server'])
     * @param string[] $fetchJoins List of joined aliases to include in the SELECT clause when hydrateObjects is enabled to avoid N+1 queries
     * @param bool $hydrateObjects Whether to hydrate full entity objects instead of flat array scalars (default: false)
     * @param null|callable(array<string, mixed>, object): array<string, mixed> $rowTransformer Callback accepting (array $row, object $entity)
     * @param null|callable(\Doctrine\ORM\QueryBuilder, string): void $queryModifier
     * @param array<string, string> $filterMappings Map of [ 'frontendDataIndex' => 'DQL expression' ] for the columns to filter by something else than what they show (e.g. a number kept as text)
     */
    public function __construct(
        private readonly string $rootEntityClass,
        private readonly string $rootAlias = 'e',
        private readonly array  $fieldMappings = [],
        private readonly array  $joins = [],
        private readonly array  $fetchJoins = [],
        private readonly bool   $hydrateObjects = false,
        ?callable               $rowTransformer = null,
        ?callable               $queryModifier = null,
        private readonly array  $filterMappings = [],
    ) {
        $this->rowTransformer = $rowTransformer;
        $this->queryModifier = $queryModifier;
    }

    public function getRootEntityClass(): string
    {
        return $this->rootEntityClass;
    }

    public function getRootAlias(): string
    {
        return $this->rootAlias;
    }

    public function getFieldMappings(): array
    {
        return $this->fieldMappings;
    }

    /**
     * @return array<string|int, string|TableJoin>
     */
    public function getJoins(): array
    {
        return $this->joins;
    }

    public function getFetchJoins(): array
    {
        return $this->fetchJoins;
    }

    public function isHydrateObjects(): bool
    {
        return $this->hydrateObjects;
    }

    public function getRowTransformer(): ?callable
    {
        return $this->rowTransformer;
    }

    public function getQueryModifier(): ?callable
    {
        return $this->queryModifier;
    }

    /**
     * Resolves a frontend dataIndex into its corresponding DQL path.
     * Only the names of fieldMappings are accepted, since the name comes from the request.
     *
     * @throws UnknownTableColumnException
     */
    public function resolveDqlPath(string $dataIndex): string
    {
        return $this->fieldMappings[$dataIndex] ?? throw new UnknownTableColumnException();
    }

    /**
     * The DQL expression that the filters on a column compare: the one of filterMappings, or the path of the column.
     *
     * @throws UnknownTableColumnException
     */
    public function resolveFilterPath(string $dataIndex): string
    {
        return $this->filterMappings[$dataIndex] ?? $this->resolveDqlPath($dataIndex);
    }
}
