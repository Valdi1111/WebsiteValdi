<?php

namespace App\PerfectworldBundle\Repository;

use App\GamesBundle\Repository\AbstractRedeemedCodeRepository;
use App\PerfectworldBundle\Entity\PerfectworldRedeemedCode;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractRedeemedCodeRepository<PerfectworldRedeemedCode>
 */
class PerfectworldRedeemedCodeRepository extends AbstractRedeemedCodeRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PerfectworldRedeemedCode::class);
    }
}
