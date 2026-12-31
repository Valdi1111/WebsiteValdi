<?php

namespace App\GamesBundle\Repository;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Entity\GamesSettings;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<GamesSettings>
 */
class GamesSettingsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GamesSettings::class);
    }

    /**
     * The settings of the user, or the default ones, not saved yet.
     */
    public function getOrDefault(User $user): GamesSettings
    {
        return $this->find($user->getId()) ?? new GamesSettings($user);
    }

    public function save(GamesSettings $settings): void
    {
        $this->getEntityManager()->persist($settings);
        $this->getEntityManager()->flush();
    }
}
