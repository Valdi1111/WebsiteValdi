<?php

namespace App\KurogamesBundle\Repository;

use App\KurogamesBundle\Entity\KurogamesAccount;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<KurogamesAccount>
 */
class KurogamesAccountRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, KurogamesAccount::class);
    }
}
