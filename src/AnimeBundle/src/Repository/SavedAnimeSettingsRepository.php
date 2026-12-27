<?php

namespace App\AnimeBundle\Repository;

use App\AnimeBundle\Entity\SavedAnimeSettings;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SavedAnimeSettings>
 */
class SavedAnimeSettingsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SavedAnimeSettings::class);
    }

    /**
     * The saved settings, or new ones with the default values, not persisted, when nothing was saved yet.
     */
    public function get(): SavedAnimeSettings
    {
        return $this->find(SavedAnimeSettings::ID) ?? new SavedAnimeSettings();
    }

    public function save(SavedAnimeSettings $settings): void
    {
        $this->getEntityManager()->persist($settings);
        $this->getEntityManager()->flush();
    }
}
