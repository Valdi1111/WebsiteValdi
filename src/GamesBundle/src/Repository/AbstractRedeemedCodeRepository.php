<?php

namespace App\GamesBundle\Repository;

use App\GamesBundle\Model\Code\RedeemedCodeInterface;
use App\GamesBundle\Model\Code\RedeemedCodeRepositoryInterface;
use App\GamesBundle\Model\Game\GameProfileInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;

/**
 * The entity of a provider has a "gameProfile", and is built with (profile, code).
 *
 * @template T of RedeemedCodeInterface
 *
 * @extends ServiceEntityRepository<T>
 */
abstract class AbstractRedeemedCodeRepository extends ServiceEntityRepository implements RedeemedCodeRepositoryInterface
{
    public function supports(GameProfileInterface $profile): bool
    {
        return is_a($profile, $this->getClassMetadata()->getAssociationTargetClass('gameProfile'));
    }

    public function findOfProfile(GameProfileInterface $profile, ?array $codes = null): array
    {
        $query = $this->createQueryBuilder('c')
            ->where('c.gameProfile = :profile')
            ->setParameter('profile', $profile);
        if ($codes !== null) {
            // The collation of the column ignores the case
            $query->andWhere('c.code IN (:codes)')
                ->setParameter('codes', $codes);
        }

        // Another process can change a row while this one waits to redeem the same code
        return $query->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
    }

    public function create(GameProfileInterface $profile, string $code): RedeemedCodeInterface
    {
        return new ($this->getEntityName())($profile, $code);
    }

    public function save(RedeemedCodeInterface ...$codes): void
    {
        foreach ($codes as $code) {
            $this->getEntityManager()->persist($code);
        }
        $this->getEntityManager()->flush();
    }

    public function remove(RedeemedCodeInterface $code): void
    {
        $this->getEntityManager()->remove($code);
        $this->getEntityManager()->flush();
    }
}
