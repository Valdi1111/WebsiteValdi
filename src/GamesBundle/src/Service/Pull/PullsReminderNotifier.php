<?php

namespace App\GamesBundle\Service\Pull;

use App\CoreBundle\Model\Notification\NotifiableUserInterface;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\GamesBundle\Model\Game\PullsReminderProfileInterface;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Reminds the players to import the pulls of the profiles that do not sync by themselves: the games delete the old
 * history after about six months.
 */
class PullsReminderNotifier
{
    /** Days without an import before the first reminder, and between two reminders */
    public const int REMINDER_DAYS = 30;

    public function __construct(
        private readonly GameProfileEmbedFactory $embedFactory,
        private readonly UnifiedNotificationService $notificationService,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Notifies the profiles whose last import and last reminder are both REMINDER_DAYS old. Skipped: a profile without
     * a recorded import (its age is unknown), and one that no notification can reach, which gets its reminder at the
     * first run after the player picks a platform and links its account.
     *
     * @param iterable<PullsReminderProfileInterface> $profiles active, with the reminder on and without automatic sync
     */
    public function remind(iterable $profiles): void
    {
        // Doctrine DATETIME columns assume the app timezone, whatever the timezone of the clock
        $timezone = new \DateTimeZone(date_default_timezone_get());
        $now = $this->embedFactory->now()->setTimezone($timezone);
        // Calendar days: the task runs at the same time every day, and a run a few seconds early must not skip a day
        $daysSince = static fn (\DateTimeImmutable $date): int => (int) $date->setTimezone($timezone)->setTime(0, 0)->diff($now->setTime(0, 0))->format('%r%a');

        foreach ($profiles as $profile) {
            $importedAt = $profile->getLastPullsImportAt();
            $user = $profile->getAccount()?->getUser();
            if ($importedAt === null || $user === null || !self::isReachable($user, $profile->getNotificationPlatforms())) {
                continue;
            }
            if ($daysSince(max($importedAt, $profile->getPullsReminderSentAt() ?? $importedAt)) < self::REMINDER_DAYS) {
                continue;
            }

            try {
                $this->notificationService->sendToUser($user, $this->embedFactory->create(
                    $profile,
                    'Pulls Import Reminder',
                    sprintf('The pulls were last imported %d days ago. The game deletes the old history after about six months: import the pulls again on the site.', $daysSince($importedAt)),
                ), $profile->getNotificationPlatforms());

                // Saved after each notification: a run that fails halfway does not notify the first profiles again
                $profile->setPullsReminderSentAt($now);
                $this->entityManager->flush();
            } catch (\Throwable $e) {
                $this->logger->error('The pulls import reminder could not be sent', [
                    'game' => $profile->getGameName(),
                    'profile_id' => $profile->getId(),
                    'exception' => $e,
                ]);
            }
        }
    }

    /**
     * UnifiedNotificationService sends nothing, and says nothing, for a platform whose account is not linked.
     *
     * @param string[] $platforms
     */
    private static function isReachable(NotifiableUserInterface $user, array $platforms): bool
    {
        $platforms = array_map('strtolower', $platforms);

        return (in_array(UnifiedNotificationService::PLATFORM_DISCORD, $platforms, true) && !empty($user->getDiscordUserId()))
            || (in_array(UnifiedNotificationService::PLATFORM_TELEGRAM, $platforms, true) && !empty($user->getTelegramChatId()));
    }
}
