<?php

namespace App\GamesBundle\Service\Notification;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\GamesBundle\Repository\GamesSettingsRepository;

/**
 * Sends the notifications of the games on the platforms that each user has chosen for the whole site (GamesSettings):
 * reminders, check-ins, codes and the state of the accounts.
 */
class GamesNotifier
{
    public function __construct(
        private readonly UnifiedNotificationService $notificationService,
        private readonly GamesSettingsRepository $settingsRepository,
    ) {
    }

    public function sendToUser(User $user, UniversalEmbed $embed): void
    {
        $this->sendToUsers([$user], $embed);
    }

    /**
     * The same embed for every user (UnifiedNotificationService::sendToUsers()): it must not hold the data of a player.
     *
     * @param iterable<User> $users
     */
    public function sendToUsers(iterable $users, UniversalEmbed $embed): void
    {
        $recipients = [];
        foreach ($users as $user) {
            $recipients[] = [$user, $this->getPlatforms($user)];
        }

        $this->notificationService->sendToUsers($recipients, $embed);
    }

    /**
     * Whether a notification reaches the user on at least one platform: chosen, and with its account linked.
     */
    public function isReachable(User $user): bool
    {
        return UnifiedNotificationService::isReachable($user, $this->getPlatforms($user));
    }

    /**
     * @return list<string>
     */
    public function getPlatforms(User $user): array
    {
        return $this->settingsRepository->getOrDefault($user)->getNotificationPlatforms();
    }
}
