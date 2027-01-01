<?php

namespace App\HoyoverseBundle\Repository;

use App\GamesBundle\Repository\EligibleGameProfilesTrait;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HoyoverseGameProfile>
 */
class HoyoverseGameProfileRepository extends ServiceEntityRepository
{
    /** @use EligibleGameProfilesTrait<HoyoverseGameProfile> */
    use EligibleGameProfilesTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HoyoverseGameProfile::class);
    }
}
