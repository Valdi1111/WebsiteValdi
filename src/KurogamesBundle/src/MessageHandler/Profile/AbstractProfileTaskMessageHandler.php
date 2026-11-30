<?php

namespace App\KurogamesBundle\MessageHandler\Profile;

use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\KurogamesBundle\Exception\KurogamesAuthException;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Model\Game\GameInterface;
use App\KurogamesBundle\Model\RuntimeAccountData;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Base of the per-profile task handlers: resolves the profile and its game service, then runs the task.
 *
 * A refused session (KurogamesAuthException) ends the message without a Messenger retry: a retry would only send
 * the dead auto token again, the account is already flagged, and the token refresh task tells the user to log in
 * again. Any other error, outages included, is logged and thrown again so Messenger retries it: a daily or weekly
 * reminder lost to a timeout would not come back before the reset.
 *
 * @template T of ProfileTaskMessageInterface
 */
abstract class AbstractProfileTaskMessageHandler
{
    /** Role data is what the game server last saved: it can be behind while the player is in game */
    public const string DATA_NOTE = 'Data from the last save of the game server.';

    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameBiz
     */
    public function __construct(
        protected readonly KurogamesGameProfileRepository $gameProfileRepository,
        #[AutowireLocator(services: 'kurogames.game.biz', indexAttribute: 'key')]
        protected readonly ServiceCollectionInterface $locatorByGameBiz,
        #[Target('kurogames')]
        protected readonly LoggerInterface $logger,
        protected readonly UnifiedNotificationService $notificationService,
    ) {
    }

    /**
     * @param T $message
     */
    abstract protected function processProfile(
        GameInterface $gameService,
        RuntimeAccountData $accountData,
        ProfileTaskMessageInterface $message,
    ): void;

    /**
     * @param T $message
     */
    protected function handleProfile(ProfileTaskMessageInterface $message): void
    {
        $profileId = $message->getGameProfileId();
        $gameProfile = $this->gameProfileRepository->find($profileId);

        if (null === $gameProfile) {
            $this->logger->warning(\sprintf('[%s] Game profile ID %d not found. Skipping.', static::class, $profileId));

            return;
        }

        $gameBiz = (string) $gameProfile->getGameBiz();
        if (!$this->locatorByGameBiz->has($gameBiz)) {
            $this->logger->warning(\sprintf('[%s] No game service for game_biz "%s" (Profile ID: %d). Skipping.', static::class, $gameBiz, $profileId));

            return;
        }

        if (null === $gameProfile->getAccount()) {
            $this->logger->warning(\sprintf('[%s] Game profile ID %d has no account. Skipping.', static::class, $profileId));

            return;
        }

        /** @var GameInterface $gameService */
        $gameService = $this->locatorByGameBiz->get($gameBiz);
        $accountData = new RuntimeAccountData()->setGameProfile($gameProfile);

        try {
            $this->processProfile($gameService, $accountData, $message);
        } catch (KurogamesAuthException $e) {
            // No retry: see the class comment. Kuro messages never hold tokens (KurogamesException)
            $this->logger->warning(\sprintf('[%s] skipped for profile ID %d: %s', static::class, $profileId, $e->getMessage()), [
                'game_profile_id' => $profileId,
                'api_code' => $e->getApiCode(),
            ]);
        } catch (\Throwable $e) {
            $context = [
                'task' => static::class,
                'game_profile_id' => $profileId,
                'uid' => $gameProfile->getGameUid(),
                'game' => $gameProfile->getGameName(),
                'exception' => $e,
            ];
            if ($e instanceof KurogamesException) {
                $context['api_code'] = $e->getApiCode();
            }

            $this->logger->error(\sprintf('Error in [%s] for profile ID %d: %s', static::class, $profileId, $e->getMessage()), $context);

            throw $e;
        }
    }

    public function sendNotificationToAccountData(RuntimeAccountData $accountData, UniversalEmbed $notification): void
    {
        $user = $accountData->getUser();
        if (null === $user) {
            return;
        }

        $this->notificationService->sendToUser($user, $notification, $accountData->getGameProfile()->getNotificationPlatforms());
    }
}
