<?php

namespace App\KurogamesBundle\Repository;

use App\GamesBundle\Repository\AbstractRedeemedCodeRepository;
use App\KurogamesBundle\Entity\KurogamesRedeemedCode;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends AbstractRedeemedCodeRepository<KurogamesRedeemedCode>
 */
class KurogamesRedeemedCodeRepository extends AbstractRedeemedCodeRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, KurogamesRedeemedCode::class);
    }
}
