<?php

namespace App\AnimeBundle\Repository;

use App\AnimeBundle\Entity\SeasonFolder;
use App\CoreBundle\Model\StandardTable\TableRepositoryInterface;
use App\CoreBundle\Model\StandardTable\TableRepositoryTrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SeasonFolder>
 *
 * @method SeasonFolder|null find($id, $lockMode = null, $lockVersion = null)
 * @method SeasonFolder|null findOneBy(array $criteria, array $orderBy = null)
 * @method SeasonFolder[]    findAll()
 * @method SeasonFolder[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class SeasonFolderRepository extends ServiceEntityRepository implements TableRepositoryInterface
{
    use TableRepositoryTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SeasonFolder::class);
    }

    /**
     * Season folder of a tracker entry, always read from the database (long-running processes such as the
     * socket listener would otherwise get the folder and offset cached in the entity manager).
     */
    public function findFresh(string $tracker, int $id): ?SeasonFolder
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.tracker = :tracker')
            ->andWhere('s.id = :id')
            ->setParameter('tracker', $tracker)
            ->setParameter('id', $id)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

}
