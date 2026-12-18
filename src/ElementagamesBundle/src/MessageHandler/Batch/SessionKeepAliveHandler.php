<?php

namespace App\ElementagamesBundle\MessageHandler\Batch;

use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Exception\ElementagamesUnavailableException;
use App\ElementagamesBundle\Message\Batch\SessionKeepAliveMessage;
use App\ElementagamesBundle\Repository\ElementagamesAccountRepository;
use App\ElementagamesBundle\Service\ElementagamesSessionKeepAliveService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Renews the session of every account and tells the owner when its state changes (first refusal, or working again).
 *
 * An unreachable Elementa is not a session problem: the account keeps its state, nobody is notified and the next run
 * tries again (same rule as the HoYoverse cookie refresh).
 */
#[AsMessageHandler]
class SessionKeepAliveHandler
{
    public function __construct(
        private readonly ElementagamesAccountRepository $accountRepository,
        private readonly ElementagamesSessionKeepAliveService $keepAliveService,
        private readonly EntityManagerInterface $entityManager,
        private readonly UnifiedNotificationService $notificationService,
        #[Target('elementagames')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(SessionKeepAliveMessage $message): void
    {
        foreach ($this->accountRepository->findAll() as $account) {
            try {
                $this->processAccount($account);
            } catch (\Throwable $e) {
                // Errors may carry request details: log class and code only
                $this->logger->error('Elementa Games session keep-alive failed.', [
                    'account_id' => $account->getId(),
                    'error_class' => $e::class,
                    'error_code' => $e->getCode(),
                ]);
            }
        }
    }

    public function processAccount(ElementagamesAccount $account): void
    {
        if (empty($account->getChannelToken()) || empty($account->getHeiToken()) || empty($account->getUdid())) {
            return;
        }

        $previouslyFailed = (bool) $account->isTokenRefreshFailed();

        try {
            $alive = $this->keepAliveService->keepAlive($account);
        } catch (ElementagamesUnavailableException) {
            $this->logger->warning('Elementa Games session keep-alive skipped: service unavailable.', [
                'account_id' => $account->getId(),
            ]);

            return;
        }

        // Saved before the notification and before the next account: a later re-login of this account is not
        // overwritten by a flush at the end of the batch, and a retry of the message does not notify twice
        $this->entityManager->flush();

        // Notify only on state transitions (restored or newly failed)
        if ($alive === $previouslyFailed) {
            try {
                $this->notifyStatus($account, $alive);
            } catch (\Throwable $e) {
                $this->logger->error('Could not notify the Elementa Games session state.', [
                    'account_id' => $account->getId(),
                    'error_class' => $e::class,
                ]);
            }
        }
    }

    public function notifyStatus(ElementagamesAccount $account, bool $recovered): void
    {
        $accountId = $account->getId();
        $notification = new UniversalEmbed()
            ->setTitle($recovered ? 'Elementa Games Session Restored' : 'Elementa Games Session Expired')
            ->setDescription($recovered
                ? "The session of Elementa Games account #{$accountId} is working again."
                : "Elementa Games refused the session of account #{$accountId}: log in again on the site (Re-login).")
            ->setColor($recovered ? 0x57F287 : 0xED4245)
            ->setFooterText('Elementa Games account')
            ->setTimestamp(new \DateTimeImmutable());

        $this->notificationService->sendToUser($account->getUser(), $notification);
    }
}
