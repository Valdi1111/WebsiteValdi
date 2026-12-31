<?php

namespace App\GamesBundle\Model\Settings;

use App\GamesBundle\Model\CheckIn\CheckInNotification;
use App\GamesBundle\Entity\GamesSettings;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/settings.
 */
final readonly class UpdateGamesSettingsRequest
{
    /**
     * @param list<string> $notificationPlatforms
     */
    public function __construct(
        #[Assert\Choice(choices: GamesSettings::DEFAULT_PLATFORMS, multiple: true)]
        #[Assert\Unique]
        #[Assert\Type('list')]
        public array $notificationPlatforms,
        public CheckInNotification $checkInNotification,
    ) {
    }
}
