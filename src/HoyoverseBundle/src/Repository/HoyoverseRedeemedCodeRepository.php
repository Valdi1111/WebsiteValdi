<?php

namespace App\HoyoverseBundle\Repository;

use App\GamesBundle\Repository\AbstractRedeemedCodeRepository;
use App\HoyoverseBundle\Entity\HoyoverseRedeemedCode;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractRedeemedCodeRepository<HoyoverseRedeemedCode>
 */
class HoyoverseRedeemedCodeRepository extends AbstractRedeemedCodeRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HoyoverseRedeemedCode::class);
    }
}
