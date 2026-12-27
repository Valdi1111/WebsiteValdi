<?php

namespace App\AnimeBundle\Repository;

use App\AnimeBundle\Entity\EpisodeRelease;
use App\AnimeBundle\Model\TrackerIdentifier;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EpisodeRelease>
 *
 * @method EpisodeRelease|null find($id, $lockMode = null, $lockVersion = null)
 * @method EpisodeRelease|null findOneBy(array $criteria, array $orderBy = null)
 * @method EpisodeRelease[]    findAll()
 * @method EpisodeRelease[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class EpisodeReleaseRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EpisodeRelease::class);
    }

    /**
     * The provider episode numbers of an anime page whose download an admin deleted.
     *
     * @param string $animePage "/play/<anime>.<id>", as EpisodeDownloadManager compares them
     * @return array<string, string> by episode page
     */
    public function findDeletedEpisodes(string $provider, string $animePage): array
    {
        return array_column($this->createQueryBuilder('r')
            ->select('r.episodeUrl', 'r.deletedEpisode')
            ->andWhere('r.provider = :provider')
            ->andWhere('r.deletedEpisode IS NOT NULL')
            ->andWhere('r.episodeUrl LIKE :pages')
            ->setParameter('provider', $provider)
            ->setParameter('pages', addcslashes($animePage, '%_\\') . '/%')
            ->getQuery()
            ->getArrayResult(), 'deletedEpisode', 'episodeUrl');
    }

    /**
     * The provider episode numbers of a series whose download of another provider an admin deleted.
     *
     * @return list<string>
     */
    public function findDeletedWithOtherProviders(string $provider, TrackerIdentifier $series): array
    {
        return array_column($this->createQueryBuilder('r')
            ->select('r.deletedEpisode')
            ->andWhere('r.provider != :provider')
            ->andWhere('r.deletedTracker = :tracker')
            ->andWhere('r.deletedTrackerId = :trackerId')
            ->setParameter('provider', $provider)
            ->setParameter('tracker', $series->getTracker())
            ->setParameter('trackerId', $series->getTrackerId())
            ->getQuery()
            ->getArrayResult(), 'deletedEpisode');
    }

}