<?php

namespace App\GryphlineBundle\Repository;

use App\GamesBundle\Repository\EligibleGameProfilesTrait;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<GryphlineGameProfile>
 */
class GryphlineGameProfileRepository extends ServiceEntityRepository
{
    /** @use EligibleGameProfilesTrait<GryphlineGameProfile> */
    use EligibleGameProfilesTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GryphlineGameProfile::class);
    }
}
