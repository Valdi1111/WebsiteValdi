<?php

namespace App\KurogamesBundle\Repository;

use App\GamesBundle\Repository\EligibleGameProfilesTrait;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<KurogamesGameProfile>
 */
class KurogamesGameProfileRepository extends ServiceEntityRepository
{
    /** @use EligibleGameProfilesTrait<KurogamesGameProfile> */
    use EligibleGameProfilesTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, KurogamesGameProfile::class);
    }
}
