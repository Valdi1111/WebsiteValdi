<?php

namespace App\HoyoverseBundle\MessageHandler\Profile;

use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Exception\ConfigurationException;
use App\HoyoverseBundle\Exception\HoyolabException;
use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\ParsedCookie;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\HoyolabCookieUtilsService;
use App\HoyoverseBundle\Service\HoyolabSessionMonitor;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * @template T of ProfileTaskMessageInterface
 */
abstract class AbstractProfileTaskMessageHandler
{
    public function __construct(
        protected readonly HoyoverseGameProfileRepository $gameProfileRepository,
        protected readonly HoyolabCookieUtilsService      $cookieUtils,
        #[AutowireLocator(services: 'hoyoverse.game.id', indexAttribute: 'key')]
        protected readonly ServiceCollectionInterface     $locatorByGameId,
        #[Target('hoyoverse')]
        protected readonly LoggerInterface                $logger,
        protected readonly UnifiedNotificationService     $notificationService,
    ) {}

    private HoyolabSessionMonitor $sessionMonitor;

    #[Required]
    public function setSessionMonitor(HoyolabSessionMonitor $sessionMonitor): void
    {
        $this->sessionMonitor = $sessionMonitor;
    }

    /**
     * @param T $message
     */
    abstract protected function processProfile(
        GameInterface              $gameService,
        RuntimeAccountData         $accountData,
        ProfileTaskMessageInterface $message
    ): void;

    /**
     * @param T $message
     */
    protected function handleProfile(ProfileTaskMessageInterface $message): void
    {
        $profileId = $message->getGameProfileId();
        $gameProfile = $this->gameProfileRepository->find($profileId);

        if (!$gameProfile) {
            $this->logger->warning(sprintf(
                '[%s] Game profile ID %d not found. Skipping.',
                static::class,
                $profileId
            ));
            return;
        }

        if (!$this->locatorByGameId->has($gameProfile->getGameId())) {
            $this->logger->warning(sprintf(
                '[%s] No game service for game_id "%d" (Profile ID: %d). Skipping.',
                static::class,
                $gameProfile->getGameId(),
                $profileId
            ));
            return;
        }

        // The exception goes to Messenger (retries, failed messages, worker log): name the account, not the cookie
        $account = $gameProfile->getAccount();
        $parsedCookie = $this->cookieUtils->tryParseCookie($account?->getCookie());
        if ($parsedCookie === null) {
            $this->endRefusedSession($gameProfile, null, ConfigurationException::invalidCookie($account?->getId()));

            return;
        }
        $accountData = new RuntimeAccountData()
            ->setParsedCookie($parsedCookie)
            ->setGameProfile($gameProfile);

        /** @var GameInterface $gameService */
        $gameService = $this->locatorByGameId->get($gameProfile->getGameId());

        try {
            $this->processProfile($gameService, $accountData, $message);
        } catch (\Throwable $e) {
            // Game maintenance: no retry and no failed message, the next scheduled run asks again
            if ($e instanceof HoyolabException && $e->isMaintenance() && $this->skipsDuringMaintenance()) {
                $this->logger->warning(sprintf(
                    '[%s] HoYoLAB in maintenance for profile ID %d (retcode %d): skipped.',
                    static::class,
                    $profileId,
                    $e->getHoyolabRetcode()
                ), [
                    'task'            => static::class,
                    'game_profile_id' => $gameProfile->getId(),
                    'uid'             => $gameProfile->getGameUid(),
                    'game'            => $gameProfile->getGameName(),
                ]);

                return;
            }

            if ($e instanceof HoyolabException && $e->isSessionRefused()) {
                $this->endRefusedSession($gameProfile, $parsedCookie, $e);

                return;
            }

            $context = [
                'task'            => static::class,
                'game_profile_id' => $gameProfile->getId(),
                'uid'             => $gameProfile->getGameUid(),
                'game'            => $gameProfile->getGameName(),
                'exception'       => $e,
            ];

            if ($e instanceof HoyolabException) {
                $context['hoyolab_retcode'] = $e->getHoyolabRetcode();
                $context['hoyolab_status']  = $e->getHoyolabStatusCode();
            }

            $this->logger->error(sprintf(
                'Error in [%s] for profile ID %d: %s',
                static::class,
                $profileId,
                $e->getMessage()
            ), $context);

            // An account without the needed token: a retry finds the same
            if ($e instanceof ConfigurationException) {
                throw new UnrecoverableMessageHandlingException($e->getMessage(), 0, $e);
            }

            // RE-THROW THE EXCEPTION to trigger Messenger retry for this single profile
            throw $e;
        }
    }

    /**
     * HoYoLAB refuses the session, or the cookie cannot be read. When only a login helps, the owner of the account is
     * told once and the task ends quietly: neither a retry nor a failed message helps anybody. When update_cookie can
     * still renew the cookie, a periodic task ends quietly too, because its next run finds the new one, and the others
     * are tried again by Messenger.
     *
     * @throws \Throwable
     */
    private function endRefusedSession(HoyoverseGameProfile $gameProfile, ?ParsedCookie $cookie, \Throwable $e): void
    {
        $account = $gameProfile->getAccount();
        $isOver = $account === null || $this->isSessionOver($account, $cookie);
        if ($account !== null && $isOver) {
            $this->sessionMonitor->reportLoss($account);
        }

        $this->logger->warning(sprintf('[%s] HoYoLAB session refused for profile ID %d.', static::class, (int) $gameProfile->getId()), [
            'task'            => static::class,
            'game_profile_id' => $gameProfile->getId(),
            'account_id'      => $account?->getId(),
            'needs_login'     => $isOver,
        ]);

        if ($isOver && $this->failsWithoutSession()) {
            throw new UnrecoverableMessageHandlingException($e->getMessage(), 0, $e);
        }
        if (!$isOver && !$this->skipsDuringMaintenance()) {
            throw $e;
        }
    }

    /**
     * Whether the task fails, without a retry, when only a new login can bring the session back: for a task whose failure
     * has to be recorded.
     */
    protected function failsWithoutSession(): bool
    {
        return false;
    }

    /**
     * Whether only a new login can bring back the session that HoYoLAB has just refused.
     */
    protected function isSessionOver(HoyoverseAccount $account, ?ParsedCookie $cookie): bool
    {
        return $this->sessionMonitor->isOver($account, $cookie);
    }

    /**
     * Whether a game maintenance answer (HoyolabException::isMaintenance()), or a refused session that update_cookie can
     * still renew, ends the task quietly.
     * True for the periodic tasks, whose next scheduled run asks again. A task that would lose its run returns false: the
     * exception then goes to the Messenger retries and the failed transport, from where it can be retried by hand.
     */
    protected function skipsDuringMaintenance(): bool
    {
        return true;
    }

    public function sendNotificationToAccountData(RuntimeAccountData $accountData, UniversalEmbed $notification): void
    {
        $this->notificationService->sendToUser(
            $accountData->getUser(),
            $notification,
            $accountData->getGameProfile()->getNotificationPlatforms()
        );
    }
}
