<?php

namespace App\GamesBundle\Entity;

use App\GamesBundle\Model\CheckIn\CheckInNotification;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\GamesBundle\Repository\GamesSettingsRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Settings of a user for the whole games site. A user without a row has the default values.
 */
#[ORM\Table(name: 'games_settings')]
#[ORM\Entity(repositoryClass: GamesSettingsRepository::class)]
class GamesSettings
{
    /** Every platform: nothing is sent to one whose account is not linked */
    public const array DEFAULT_PLATFORMS = [UnifiedNotificationService::PLATFORM_DISCORD, UnifiedNotificationService::PLATFORM_TELEGRAM];

    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private User $user;

    /**
     * @var list<string>
     */
    #[ORM\Column]
    private array $notificationPlatforms = self::DEFAULT_PLATFORMS;

    #[ORM\Column(length: 16, options: ['default' => CheckInNotification::Always->value])]
    private CheckInNotification $checkInNotification = CheckInNotification::Always;

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    /**
     * @return list<string>
     */
    public function getNotificationPlatforms(): array
    {
        return $this->notificationPlatforms;
    }

    /**
     * @param list<string> $notificationPlatforms
     */
    public function setNotificationPlatforms(array $notificationPlatforms): static
    {
        $this->notificationPlatforms = $notificationPlatforms;

        return $this;
    }

    public function getCheckInNotification(): CheckInNotification
    {
        return $this->checkInNotification;
    }

    public function setCheckInNotification(CheckInNotification $checkInNotification): static
    {
        $this->checkInNotification = $checkInNotification;

        return $this;
    }
}
