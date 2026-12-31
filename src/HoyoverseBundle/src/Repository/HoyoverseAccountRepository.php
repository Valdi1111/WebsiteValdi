<?php

namespace App\HoyoverseBundle\Repository;

use App\HoyoverseBundle\Entity\HoyoverseAccount;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HoyoverseAccount>
 */
class HoyoverseAccountRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HoyoverseAccount::class);
    }

    /**
     * Saves the flag of a lost session in one conditional UPDATE, which leaves the entity as it is.
     *
     * @return bool false when the database already has this value: another process saved it first
     */
    public function changeCookieRefreshFailed(HoyoverseAccount $account, bool $failed): bool
    {
        return $this->getEntityManager()
            ->createQuery('UPDATE ' . HoyoverseAccount::class . ' a SET a.cookieRefreshFailed = :failed WHERE a.id = :id AND a.cookieRefreshFailed <> :failed')
            ->setParameter('failed', $failed)
            ->setParameter('id', $account->getId())
            ->execute() > 0;
    }
}
