<?php

namespace App\HoyoverseBundle\MessageHandler;

use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Exception\ConfigurationException;
use App\HoyoverseBundle\Exception\HoyolabUnavailableException;
use App\HoyoverseBundle\Message\UpdateCookieMessage;
use App\HoyoverseBundle\Repository\HoyoverseAccountRepository;
use App\HoyoverseBundle\Service\HoyolabCookieUtilsService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Message handler responsible for periodically refreshing expired HoYoLAB session tokens
 * for all registered accounts and dispatching failure/recovery notifications.
 */
#[AsMessageHandler]
class UpdateCookieMessageHandler
{
    public function __construct(
        private readonly HoyoverseAccountRepository $accountRepository,
        private readonly HoyolabCookieUtilsService  $cookieUtils,
        private readonly EntityManagerInterface     $entityManager,
        private readonly UnifiedNotificationService $notificationService,
    ) {
    }

    /**
     * Iterates over all configured accounts and executes token refresh routines.
     */
    public function __invoke(UpdateCookieMessage $message): void
    {
        $accounts = $this->accountRepository->findAll();

        foreach ($accounts as $account) {
            try {
                $this->processAccount($account);
            } catch (\Throwable $e) {
                $this->cookieUtils->getLogger()->error(
                    "Error updating cookie for account {$account->getId()}: {$e->getMessage()}"
                );
            }
        }
    }

    /**
     * Processes token renewal for an individual HoYoverse account.
     * Evaluates whether notification dispatch is needed based on state transition.
     */
    public function processAccount(HoyoverseAccount $account): void
    {
        $rawCookie = $account->getCookie();
        if (empty($rawCookie)) {
            return;
        }

        // __invoke() logs the message: name the account, not the cookie
        $parsedCookie = $this->cookieUtils->tryParseCookie($rawCookie)
            ?? throw ConfigurationException::invalidCookie($account->getId());

        // Skip renewal if no renewal secret (stoken_v2) is configured
        if (!$parsedCookie->canAutoRenew()) {
            return;
        }

        try {
            $success = $this->cookieUtils->renew($parsedCookie);
        } catch (HoyolabUnavailableException $e) {
            // HoYoverse unreachable (e.g. the server is offline), or an answer that does not ask for a login ("System
            // busy"): it says nothing about the cookie, so keep the current state, send no notification and try again
            // at the next run
            $this->cookieUtils->getLogger()->warning(sprintf('Cookie refresh skipped for account %d: %s', $account->getId(), $e->getMessage()));

            return;
        }
        $previouslyFailed = $account->isCookieRefreshFailed();

        // Notification condition: notify only on state transitions (restored or newly failed)
        $shouldNotify = $success ? $previouslyFailed : !$previouslyFailed;

        if ($success) {
            $account->setCookie($parsedCookie->toStorageString());
            $account->setCookieRefreshFailed(false);
            $account->setLastCookieRefreshedAt(new \DateTimeImmutable());
        } else {
            $account->setCookieRefreshFailed(true);
        }

        // Saved before the notification and before the next account: a later login of this account is not overwritten by
        // a flush at the end of the batch, and a retry of the message does not notify twice
        $this->entityManager->flush();

        if ($shouldNotify) {
            try {
                $this->notifyStatus($account, $success);
            } catch (\Throwable $e) {
                $this->cookieUtils->getLogger()->error(
                    "Could not notify account {$account->getId()}: {$e->getMessage()}"
                );
            }
        }
    }

    /**
     * Dispatches a notification to the account owner indicating recovery or failure.
     *
     * @param HoyoverseAccount $account   The target HoYoverse account entity.
     * @param bool             $recovered True if credentials were successfully restored, false on failure.
     */
    public function notifyStatus(HoyoverseAccount $account, bool $recovered): void
    {
        $accountId = $account->getId();
        $title = $recovered ? 'HoYoLAB Cookie Refresh Restored' : 'HoYoLAB Cookie Refresh Failed';
        $description = $recovered
            ? "Cookie refresh is working again for HoYoLAB account #{$accountId}."
            : "The session of HoYoLAB account #{$accountId} can no longer be renewed: log in again on the site (Re-login), or check-in, reminders and code redemption will stop.";

        $notification = new UniversalEmbed()
            ->setTitle($title)
            ->setDescription($description)
            ->setColor($recovered ? 0x57F287 : 0xED4245)
            ->setFooterText('HoYoverse account')
            ->setTimestamp(new \DateTimeImmutable());

        $this->notificationService->sendToUser($account->getUser(), $notification);
    }
}
