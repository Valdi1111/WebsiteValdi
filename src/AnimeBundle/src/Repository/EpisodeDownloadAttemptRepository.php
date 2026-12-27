<?php

namespace App\AnimeBundle\Repository;

use App\AnimeBundle\Entity\EpisodeDownloadAttempt;
use App\AnimeBundle\Model\EpisodeDownloadState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EpisodeDownloadAttempt>
 *
 * @method EpisodeDownloadAttempt|null find($id, $lockMode = null, $lockVersion = null)
 * @method EpisodeDownloadAttempt|null findOneBy(array $criteria, array $orderBy = null)
 * @method EpisodeDownloadAttempt[]    findAll()
 * @method EpisodeDownloadAttempt[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class EpisodeDownloadAttemptRepository extends ServiceEntityRepository
{

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EpisodeDownloadAttempt::class);
    }

    /**
     * Whether an attempt was cancelled, read from the database (the entities of a running worker are not refreshed).
     */
    public function isCancelled(int $id): bool
    {
        return $this->count(['id' => $id, 'state' => EpisodeDownloadState::cancelled]) > 0;
    }

}
