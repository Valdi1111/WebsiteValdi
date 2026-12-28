<?php

namespace App\MangaBundle\Repository;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\PartMetadata;
use App\MangaBundle\Entity\Series;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PartMetadata>
 *
 * @method PartMetadata|null find($id, $lockMode = null, $lockVersion = null)
 * @method PartMetadata|null findOneBy(array $criteria, array $orderBy = null)
 * @method PartMetadata[]    findAll()
 * @method PartMetadata[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class PartMetadataRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PartMetadata::class);
    }

    /**
     * The metadata of a part, new ones when it has none yet: they are saved with the next flush.
     */
    public function findOrNew(Part $part): PartMetadata
    {
        $metadata = $this->find($part->getId());
        if ($metadata === null) {
            $metadata = new PartMetadata($part);
            $this->getEntityManager()->persist($metadata);
        }

        return $metadata;
    }

    /**
     * @param list<int> $ids of the parts
     *
     * @return array<int, PartMetadata> by the id of the part
     */
    public function findByParts(array $ids): array
    {
        return self::byPart($ids === [] ? [] : $this->findBy(['part' => $ids]));
    }

    /**
     * The ones of every part of a series, also of the missing ones.
     *
     * @return array<int, PartMetadata> by the id of the part
     */
    public function findBySeries(Series $series): array
    {
        return self::byPart($this->createQueryBuilder('m')
            ->innerJoin('m.part', 'p')
            ->andWhere('p.series = :series')
            ->setParameter('series', $series)
            ->getQuery()
            ->getResult());
    }

    /**
     * @param array<PartMetadata> $rows
     *
     * @return array<int, PartMetadata>
     */
    private static function byPart(array $rows): array
    {
        $metadata = [];
        foreach ($rows as $row) {
            $metadata[(int) $row->getPart()->getId()] = $row;
        }

        return $metadata;
    }
}
