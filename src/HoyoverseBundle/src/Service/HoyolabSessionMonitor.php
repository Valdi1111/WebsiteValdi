<?php

namespace App\HoyoverseBundle\Service;

use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Model\ParsedCookie;
use App\HoyoverseBundle\Repository\HoyoverseAccountRepository;
use Psr\Clock\ClockInterface;

/**
 * For the tasks that find a session refused by HoYoLAB: whether only a new login can bring it back, and in that case
 * tells the owner of the account, once. The memory is the flag cookie_refresh_failed, which the login clears.
 */
class HoyolabSessionMonitor
{
    /** update_cookie runs every 4 hours: when no renewal has worked for this long, the next ones will not either */
    private const string RENEWAL_OVERDUE_AFTER = '1 day';

    public function __construct(
        private readonly HoyoverseAccountRepository $accountRepository,
        private readonly UnifiedNotificationService $notificationService,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param ParsedCookie|null $cookie null when the stored cookie cannot be read
     */
    public function isOver(HoyoverseAccount $account, ?ParsedCookie $cookie): bool
    {
        if ($cookie === null || !$cookie->canAutoRenew() || $account->isCookieRefreshFailed()) {
            return true;
        }

        $renewedAt = $account->getLastCookieRefreshedAt() ?? $account->getAddedAt();

        return $renewedAt !== null && $renewedAt < $this->clock->now()->modify('-' . self::RENEWAL_OVERDUE_AFTER);
    }

    public function reportLoss(HoyoverseAccount $account): void
    {
        // False when the owner was already told, also by another worker a moment ago
        if (!$this->accountRepository->changeCookieRefreshFailed($account, true)) {
            return;
        }
        $account->setCookieRefreshFailed(true);

        $this->notificationService->sendToUser($account->getUser(), new UniversalEmbed()
            ->setTitle('HoYoLAB Session Expired')
            ->setDescription("HoYoLAB refused the session of account #{$account->getId()}: log in again on the site (Re-login). Check-in, reminders and code redemption are paused until then.")
            ->setColor(0xED4245)
            ->setFooterText('HoYoverse account')
            ->setTimestamp($this->clock->now()));
    }
}
