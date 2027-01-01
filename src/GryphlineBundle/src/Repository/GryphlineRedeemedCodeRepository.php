<?php

namespace App\GryphlineBundle\Repository;

use App\GamesBundle\Repository\AbstractRedeemedCodeRepository;
use App\GryphlineBundle\Entity\GryphlineRedeemedCode;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractRedeemedCodeRepository<GryphlineRedeemedCode>
 */
class GryphlineRedeemedCodeRepository extends AbstractRedeemedCodeRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GryphlineRedeemedCode::class);
    }
}
