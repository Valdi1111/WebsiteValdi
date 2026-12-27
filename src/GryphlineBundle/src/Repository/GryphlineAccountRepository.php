<?php

namespace App\GryphlineBundle\Repository;

use App\GryphlineBundle\Entity\GryphlineAccount;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<GryphlineAccount>
 */
class GryphlineAccountRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GryphlineAccount::class);
    }

    /**
     * Saves the flag of a lost session in one conditional UPDATE, which leaves the entity as it is.
     *
     * @return bool false when the database already has this value: another process saved it first
     */
    public function changeTokenRefreshFailed(GryphlineAccount $account, bool $failed): bool
    {
        return $this->getEntityManager()
            ->createQuery('UPDATE ' . GryphlineAccount::class . ' a SET a.tokenRefreshFailed = :failed WHERE a.id = :id AND a.tokenRefreshFailed <> :failed')
            ->setParameter('failed', $failed)
            ->setParameter('id', $account->getId())
            ->execute() > 0;
    }
}
