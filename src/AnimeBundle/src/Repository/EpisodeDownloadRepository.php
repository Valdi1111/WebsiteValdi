<?php

namespace App\AnimeBundle\Repository;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\CoreBundle\Model\StandardTable\TableRepositoryInterface;
use App\CoreBundle\Model\StandardTable\TableRepositoryTrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EpisodeDownload>
 *
 * @method EpisodeDownload|null find($id, $lockMode = null, $lockVersion = null)
 * @method EpisodeDownload|null findOneBy(array $criteria, array $orderBy = null)
 * @method EpisodeDownload[]    findAll()
 * @method EpisodeDownload[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class EpisodeDownloadRepository extends ServiceEntityRepository implements TableRepositoryInterface
{
    use TableRepositoryTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EpisodeDownload::class);
    }

    /**
     * @return EpisodeDownload[]
     */
    public function findByTracker(string $tracker, int $trackerId, ?bool $isTrigger = null): array
    {
        $qb = $this->createQueryBuilder('e')
            ->innerJoin('e.trackers', 't')
            ->andWhere('t.tracker = :tracker')
            ->andWhere('t.trackerId = :trackerId')
            ->setParameter('tracker', $tracker)
            ->setParameter('trackerId', $trackerId);
        if ($isTrigger !== null) {
            $qb->andWhere('t.isTrigger = :isTrigger')
                ->setParameter('isTrigger', $isTrigger);
        }
        return $qb->getQuery()
            ->getResult();
    }

    /**
     * Downloads of a series: the ones whose trigger tracker is $tracker/$trackerId, any provider and state.
     *
     * @return EpisodeDownload[] ordered by id
     */
    public function findSeriesDownloads(string $tracker, int $trackerId): array
    {
        return $this->createQueryBuilder('e')
            ->innerJoin('e.trackers', 't', 'WITH', 't.isTrigger = true')
            ->andWhere('t.tracker = :tracker')
            ->andWhere('t.trackerId = :trackerId')
            ->setParameter('tracker', $tracker)
            ->setParameter('trackerId', $trackerId)
            ->orderBy('e.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Downloads of one provider episode page (used for downloads without a trigger tracker).
     *
     * @return EpisodeDownload[] ordered by id
     */
    public function findByProviderAndEpisodeUrl(string $provider, string $episodeUrl): array
    {
        return $this->findBy(['provider' => $provider, 'episodeUrl' => $episodeUrl], ['id' => 'ASC']);
    }

    /**
     * Downloads whose file is exactly $folder/$file.
     *
     * The columns use a case-insensitive collation while the library filesystem is case-sensitive,
     * so the SQL match is narrowed to an exact, byte-for-byte comparison in PHP.
     *
     * @return EpisodeDownload[] ordered by id
     */
    public function findByFolderAndFile(string $folder, string $file): array
    {
        $candidates = $this->findBy(['folder' => $folder, 'file' => $file], ['id' => 'ASC']);

        return array_values(array_filter(
            $candidates,
            static fn(EpisodeDownload $download): bool => $download->getFolder() === $folder && $download->getFile() === $file,
        ));
    }

}
