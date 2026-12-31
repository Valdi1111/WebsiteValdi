<?php

namespace App\Tests\CoreBundle\Doctrine;

use Doctrine\Deprecations\Deprecation;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * For a KernelTestCase: records the DQL a repository builds, without running it, then compiles that DQL with the
 * real entity manager and mappings. No database is needed: the server version comes from DATABASE_URL, so
 * compiling never connects. Compiling catches unknown fields and associations, and counts Doctrine deprecations.
 */
trait RepositoryDqlTrait
{
    /** @var list<string> */
    private array $recordedDql = [];
    /** @var list<array<string, mixed>> the parameters of each one, by name */
    private array $recordedParameters = [];
    /** @var list<?int> */
    private array $recordedMaxResults = [];

    /**
     * A registry whose entity manager builds real query builders but never runs a query: each DQL is recorded
     * and every result is empty.
     *
     * @param class-string $entityClass
     */
    private function recordingRegistry(string $entityClass): ManagerRegistry
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn(new ClassMetadata($entityClass));
        $entityManager->method('createQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($entityManager));
        $entityManager->method('createQuery')->willReturnCallback(function (string $dql): Query {
            $this->recordedDql[] = $dql;

            $index = count($this->recordedDql) - 1;
            $this->recordedParameters[$index] = [];
            $this->recordedMaxResults[$index] = null;

            $query = $this->createStub(Query::class);
            $query->method('setParameters')->willReturnCallback(function (iterable $parameters) use ($query, $index): Query {
                foreach ($parameters as $name => $parameter) {
                    $this->recordedParameters[$index][$parameter instanceof Parameter ? $parameter->getName() : $name] = $parameter instanceof Parameter ? $parameter->getValue() : $parameter;
                }

                return $query;
            });
            $query->method('setFirstResult')->willReturnSelf();
            $query->method('setMaxResults')->willReturnCallback(function (?int $maxResults) use ($query, $index): Query {
                $this->recordedMaxResults[$index] = $maxResults;

                return $query;
            });
            $query->method('setHint')->willReturnSelf();
            $query->method('getArrayResult')->willReturn([]);
            $query->method('getResult')->willReturn([]);
            $query->method('getOneOrNullResult')->willReturn(null);

            return $query;
        });

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        return $registry;
    }

    /**
     * Compiles DQL to SQL with the real mappings and returns the SQL with the deprecations the compilation
     * triggered, keyed by link (e.g. https://github.com/doctrine/orm/issues/12192).
     *
     * @return array{sql: string, deprecations: array<string, int>}
     */
    private function compileDql(string $dql): array
    {
        self::bootKernel();
        $entityManager = static::getContainer()->get('doctrine')->getManager();

        // After the boot, so the type the framework chose (trigger) is kept and counting is added on top
        Deprecation::enableTrackingDeprecations();
        // The version of the server may be deprecated (MySQL below 8.4): it is not a deprecation of the DQL
        $entityManager->getConnection()->getDatabasePlatform();
        $before = Deprecation::getTriggeredDeprecations();

        $query = $entityManager->createQuery($dql);
        // A fresh parse every time: the query cache would skip the parser, and its deprecations, for a DQL seen before
        $query->useQueryCache(false);
        $sql = $query->getSQL();

        $deprecations = [];
        foreach (Deprecation::getTriggeredDeprecations() as $link => $count) {
            if ($count > ($before[$link] ?? 0)) {
                $deprecations[$link] = $count - ($before[$link] ?? 0);
            }
        }

        return ['sql' => is_array($sql) ? implode('; ', $sql) : $sql, 'deprecations' => $deprecations];
    }
}
