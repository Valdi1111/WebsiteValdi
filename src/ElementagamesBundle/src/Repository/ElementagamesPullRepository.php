<?php

namespace App\ElementagamesBundle\Repository;

use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Entity\ElementagamesPull;
use App\ElementagamesBundle\Model\Pull\ImportedPullRecord;
use App\GamesBundle\Model\Pull\PullOrigin;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ElementagamesPull>
 */
class ElementagamesPullRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ElementagamesPull::class);
    }

    /**
     * Chronologically sorted rows of one pool (oldest first), as plain arrays.
     *
     * Rows sharing a second are ordered by position, highest first (position 0 is the most recent record of the
     * second). "origin" is hydrated as a PullOrigin case.
     *
     * @return list<array<string, mixed>>
     */
    public function findBannerRows(ElementagamesGameProfile $profile, string $poolId): array
    {
        return $this->createQueryBuilder('p')
            ->select('p.id, p.poolId, p.bannerName, p.pulledAt, p.groupPosition, p.itemName, p.itemType, p.level, p.rarity, p.isUp, p.origin')
            ->where('p.gameProfile = :profile')
            ->andWhere('p.poolId = :poolId')
            ->setParameter('profile', $profile)
            ->setParameter('poolId', $poolId)
            ->orderBy('p.pulledAt', \SortDirection::Ascending)
            ->addOrderBy('p.groupPosition', \SortDirection::Descending)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Stored identities of one pool, keyed by "Y-m-d H:i:s|position" (ImportedPullRecord::buildIdentityKey()).
     *
     * @return array<string, array{id: int, fingerprint: string, pulledAt: string, origin: PullOrigin}>
     */
    public function findIdentityMap(ElementagamesGameProfile $profile, string $poolId): array
    {
        $rows = $this->createQueryBuilder('p')
            ->select('p.id, p.pulledAt, p.groupPosition, p.itemName, p.itemType, p.level, p.bannerName, p.origin')
            ->where('p.gameProfile = :profile')
            ->andWhere('p.poolId = :poolId')
            ->setParameter('profile', $profile)
            ->setParameter('poolId', $poolId)
            ->getQuery()
            ->getArrayResult();

        $map = [];
        foreach ($rows as $row) {
            /** @var \DateTimeImmutable $pulledAt */
            $pulledAt = $row['pulledAt'];
            $wallClock = $pulledAt->format('Y-m-d H:i:s');
            $map[ImportedPullRecord::buildIdentityKey($wallClock, (int) $row['groupPosition'])] = [
                'id' => (int) $row['id'],
                'fingerprint' => ImportedPullRecord::buildFingerprint((string) $row['itemName'], $row['itemType'], (int) $row['level'], $row['bannerName']),
                'pulledAt' => $wallClock,
                'origin' => $row['origin'] instanceof PullOrigin ? $row['origin'] : (PullOrigin::tryFrom((string) $row['origin']) ?? PullOrigin::Recorded),
            ];
        }

        return $map;
    }

    /**
     * Pools holding pulls of the profile, with the banner name of their newest row.
     *
     * @return array<string, ?string> Pool id => banner name (pool ids made of digits become integer keys)
     */
    public function findPoolNames(ElementagamesGameProfile $profile): array
    {
        $rows = $this->createQueryBuilder('p')
            ->select('p.poolId, p.bannerName, MAX(p.pulledAt) AS lastPulledAt')
            ->where('p.gameProfile = :profile')
            ->setParameter('profile', $profile)
            ->groupBy('p.poolId, p.bannerName')
            ->getQuery()
            ->getArrayResult();

        $latest = [];
        foreach ($rows as $row) {
            $poolId = (string) $row['poolId'];
            // MAX() comes back as the database string, "Y-m-d H:i:s": fixed width, so it sorts chronologically
            $lastPulledAt = (string) $row['lastPulledAt'];
            if (!isset($latest[$poolId]) || strcmp($lastPulledAt, $latest[$poolId]['at']) > 0) {
                $latest[$poolId] = ['at' => $lastPulledAt, 'name' => $row['bannerName']];
            }
        }

        return array_map(static fn (array $pool): ?string => $pool['name'], $latest);
    }

    /**
     * @param list<int> $ids
     */
    public function deleteByIds(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return (int) $this->createQueryBuilder('p')
            ->delete()
            ->where('p.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute();
    }
}
