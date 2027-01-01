<?php

namespace App\GamesBundle\Repository;

use App\GamesBundle\Entity\GameCode;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<GameCode>
 */
class GameCodeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GameCode::class);
    }

    /**
     * @param list<string> $codes whatever their case
     *
     * @return list<GameCode> the active codes of the game, and these ones, newest first
     */
    public function findActiveOr(string $game, array $codes): array
    {
        return $this->createQueryBuilder('c')
            ->where('c.game = :game')
            ->andWhere('c.active = true OR c.code IN (:codes)')
            ->setParameter('game', $game)
            ->setParameter('codes', $codes)
            ->orderBy('c.seenAt', 'DESC')
            ->addOrderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @param list<GameCode> $codes
     */
    public function save(array $codes): void
    {
        foreach ($codes as $code) {
            $this->getEntityManager()->persist($code);
        }
        $this->getEntityManager()->flush();
    }
}
