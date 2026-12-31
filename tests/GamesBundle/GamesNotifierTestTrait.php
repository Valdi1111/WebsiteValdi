<?php

namespace App\Tests\GamesBundle;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\GamesBundle\Entity\GamesSettings;
use App\GamesBundle\Repository\GamesSettingsRepository;
use App\GamesBundle\Service\Notification\GamesNotifier;

/**
 * The real GamesNotifier, with the settings in memory and nothing sent.
 */
trait GamesNotifierTestTrait
{
    /**
     * @param \Closure(list<array{User, list<string>}>, \App\CoreBundle\Model\Notification\UniversalEmbed): void $send
     * @param (\Closure(User): list<string>)|null $platformsOf the choice of each user, by default the one of a new user
     */
    private function gamesNotifier(\Closure $send, ?\Closure $platformsOf = null): GamesNotifier
    {
        $settings = $this->createStub(GamesSettingsRepository::class);
        $settings->method('getOrDefault')->willReturnCallback(static function (User $user) use ($platformsOf): GamesSettings {
            $settings = new GamesSettings($user);

            return $platformsOf === null ? $settings : $settings->setNotificationPlatforms($platformsOf($user));
        });
        $notificationService = $this->createStub(UnifiedNotificationService::class);
        $notificationService->method('sendToUsers')->willReturnCallback($send);

        return new GamesNotifier($notificationService, $settings);
    }
}
