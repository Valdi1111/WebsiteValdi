<?php

namespace App\ElementagamesBundle\Repository;

use App\ElementagamesBundle\Entity\ElementagamesAccount;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ElementagamesAccount>
 */
class ElementagamesAccountRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ElementagamesAccount::class);
    }
}
