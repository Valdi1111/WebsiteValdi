<?php

namespace App\KurogamesBundle\Repository;

use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Entity\KurogamesPull;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<KurogamesPull>
 */
class KurogamesPullRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, KurogamesPull::class);
    }

    /**
     * Chronologically sorted rows of one banner type (oldest first), as plain arrays.
     *
     * Rows sharing a second are ordered by position, highest first (position 0 is the most recent record);
     * manual and filler rows have negative positions. "origin" is hydrated as a PullOrigin case.
     *
     * @return list<array<string, mixed>>
     */
    public function findBannerRows(KurogamesGameProfile $profile, int $cardPoolType): array
    {
        return $this->createQueryBuilder('p')
            ->select('p.id, p.cardPoolType, p.pulledAt, p.groupPosition, p.resourceId, p.resourceType, p.name, p.rarity, p.origin, p.declaredPity, p.isUp, p.source')
            ->where('p.gameProfile = :profile')
            ->andWhere('p.cardPoolType = :cardPoolType')
            ->setParameter('profile', $profile)
            ->setParameter('cardPoolType', $cardPoolType)
            ->orderBy('p.pulledAt', \SortDirection::Ascending)
            ->addOrderBy('p.groupPosition', \SortDirection::Descending)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Existing identities of one banner type, keyed by "Y-m-d H:i:s|position" (rows of every origin).
     *
     * @return array<string, array{id: int, resourceId: ?int}>
     */
    public function findIdentityMap(KurogamesGameProfile $profile, int $cardPoolType): array
    {
        $rows = $this->createQueryBuilder('p')
            ->select('p.id, p.pulledAt, p.groupPosition, p.resourceId')
            ->where('p.gameProfile = :profile')
            ->andWhere('p.cardPoolType = :cardPoolType')
            ->setParameter('profile', $profile)
            ->setParameter('cardPoolType', $cardPoolType)
            ->getQuery()
            ->getArrayResult();

        $map = [];
        foreach ($rows as $row) {
            /** @var \DateTimeImmutable $pulledAt */
            $pulledAt = $row['pulledAt'];
            $map[self::buildIdentityKey($pulledAt->format('Y-m-d H:i:s'), (int) $row['groupPosition'])] = [
                'id' => (int) $row['id'],
                'resourceId' => null !== $row['resourceId'] ? (int) $row['resourceId'] : null,
            ];
        }

        return $map;
    }

    /**
     * Card pool types holding at least one row of the profile.
     *
     * @return list<int>
     */
    public function findUsedCardPoolTypes(KurogamesGameProfile $profile): array
    {
        $rows = $this->createQueryBuilder('p')
            ->select('DISTINCT p.cardPoolType')
            ->where('p.gameProfile = :profile')
            ->setParameter('profile', $profile)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $rows);
    }

    public static function buildIdentityKey(string $pulledAt, int $groupPosition): string
    {
        return $pulledAt.'|'.$groupPosition;
    }
}
