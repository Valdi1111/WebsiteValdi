<?php

namespace App\AnimeBundle\Repository;

use App\AnimeBundle\Entity\SeasonFolderOperation;
use App\AnimeBundle\Model\Reorganization\SeasonFolderOperationState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SeasonFolderOperation>
 */
class SeasonFolderOperationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SeasonFolderOperation::class);
    }

    /**
     * The oldest operation left half done, always read from the database.
     */
    public function findPending(): ?SeasonFolderOperation
    {
        try {
            return $this->createQueryBuilder('o')
                ->andWhere('o.state IN (:states)')
                ->setParameter('states', [SeasonFolderOperationState::prepared->value, SeasonFolderOperationState::db_saved->value])
                ->orderBy('o.id', \SortDirection::Ascending)
                ->setMaxResults(1)
                ->getQuery()
                ->setHint(Query::HINT_REFRESH, true)
                ->getOneOrNullResult();
        } catch (TableNotFoundException) {
            // During a deploy, the new code can run for a moment before its migration: no table, no operation
            return null;
        }
    }
}
