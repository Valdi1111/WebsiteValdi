<?php

namespace App\AnimeBundle\Entity;

use App\AnimeBundle\Repository\SavedAnimeSettingsRepository;
use App\AnimeBundle\Service\Provider\AnimeWorldProvider;
use App\AnimeBundle\Service\Tracker\MyAnimeListTracker;
use Doctrine\ORM\Mapping as ORM;

/**
 * What the anime admins saved in the Settings page: one row, which exists only after the first save. Its default values
 * are the ones that apply without a row. Read it through App\AnimeBundle\Service\AnimeSettings.
 */
#[ORM\Table(name: 'anime_settings')]
#[ORM\Entity(repositoryClass: SavedAnimeSettingsRepository::class)]
class SavedAnimeSettings
{
    public const int ID = 1;

    #[ORM\Id]
    #[ORM\Column]
    private int $id = self::ID;

    #[ORM\Column(length: 50)]
    private string $mainTracker = MyAnimeListTracker::TRACKER_NAME;

    #[ORM\Column(length: 50)]
    private string $mainProvider = AnimeWorldProvider::PROVIDER_NAME;

    /** @var array<string, string> user name by tracker, without the trackers that use the one of .env */
    #[ORM\Column]
    private array $trackerUsers = [];

    /** @var array<string, list<string>> list statuses (ListAnimeStatus) by tracker, without the trackers never saved */
    #[ORM\Column]
    private array $downloadStatuses = [];

    public function getMainTracker(): string
    {
        return $this->mainTracker;
    }

    public function setMainTracker(string $mainTracker): static
    {
        $this->mainTracker = $mainTracker;

        return $this;
    }

    public function getMainProvider(): string
    {
        return $this->mainProvider;
    }

    public function setMainProvider(string $mainProvider): static
    {
        $this->mainProvider = $mainProvider;

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function getTrackerUsers(): array
    {
        return $this->trackerUsers;
    }

    /**
     * @param array<string, string> $trackerUsers
     */
    public function setTrackerUsers(array $trackerUsers): static
    {
        $this->trackerUsers = $trackerUsers;

        return $this;
    }

    /**
     * @return array<string, list<string>>
     */
    public function getDownloadStatuses(): array
    {
        return $this->downloadStatuses;
    }

    /**
     * @param array<string, list<string>> $downloadStatuses
     */
    public function setDownloadStatuses(array $downloadStatuses): static
    {
        $this->downloadStatuses = $downloadStatuses;

        return $this;
    }
}
