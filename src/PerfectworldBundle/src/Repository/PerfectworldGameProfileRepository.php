<?php

namespace App\PerfectworldBundle\Repository;

use App\GamesBundle\Repository\EligibleGameProfilesTrait;
use App\PerfectworldBundle\Entity\PerfectworldGameProfile;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PerfectworldGameProfile>
 */
class PerfectworldGameProfileRepository extends ServiceEntityRepository
{
    /** @use EligibleGameProfilesTrait<PerfectworldGameProfile> */
    use EligibleGameProfilesTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PerfectworldGameProfile::class);
    }
}
