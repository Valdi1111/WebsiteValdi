<?php

namespace App\GamesBundle\Repository;

use App\GamesBundle\Model\Game\GameProfileInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;

/**
 * The profiles that a scheduled task runs for: active, with the setting of the task on, of one game or region when given.
 *
 * @template T of GameProfileInterface
 *
 * @mixin ServiceEntityRepository<T>
 */
trait EligibleGameProfilesTrait
{
    /**
     * @param string|null $featureFlagField property of the profile that turns the task on, null for a task without one
     *
     * @return list<T>
     */
    public function findEligibleProfiles(?string $featureFlagField, ?string $gameBiz = null, ?string $timezone = null): array
    {
        return $this->createEligibleProfilesQuery($featureFlagField, $gameBiz, $timezone)
            ->addSelect('a')
            ->getQuery()
            ->getResult();
    }

    /**
     * @param string|null $featureFlagField property of the profile that turns the task on, null for a task without one
     *
     * @return list<array{id: int, gameId: ?int, gameBiz: string}>
     */
    public function findEligibleProfileIds(?string $featureFlagField, ?string $gameBiz = null, ?string $timezone = null): array
    {
        return $this->createEligibleProfilesQuery($featureFlagField, $gameBiz, $timezone)
            ->select('p.id', 'p.gameId', 'p.gameBiz')
            ->getQuery()
            ->getResult();
    }

    private function createEligibleProfilesQuery(?string $featureFlagField, ?string $gameBiz, ?string $timezone): QueryBuilder
    {
        $qb = $this->createQueryBuilder('p')
            ->innerJoin('p.account', 'a')
            ->where('p.active = :profileActive')
            ->setParameter('profileActive', true);

        if ($featureFlagField !== null) {
            $qb->andWhere(sprintf('p.%s = :featureEnabled', $featureFlagField))
                ->setParameter('featureEnabled', true);
        }

        if ($gameBiz !== null) {
            $qb->andWhere('p.gameBiz = :gameBiz')
                ->setParameter('gameBiz', $gameBiz);
        }

        if ($timezone !== null) {
            $qb->andWhere('p.parsedTimezone = :timezone')
                ->setParameter('timezone', $timezone);
        }

        return $qb;
    }
}
