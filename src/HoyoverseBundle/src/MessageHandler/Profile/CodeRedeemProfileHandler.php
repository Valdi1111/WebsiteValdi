<?php

namespace App\HoyoverseBundle\MessageHandler\Profile;

use App\HoyoverseBundle\Exception\CodeRedeemFailedException;
use App\HoyoverseBundle\Message\Profile\CodeRedeemProfileMessage;
use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\Game\HasAutoCodeRedemptionInterface;
use App\HoyoverseBundle\Model\RedeemableCode;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use App\HoyoverseBundle\Service\Code\CodeRedeemThrottle;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @implements AbstractProfileTaskMessageHandler<CodeRedeemProfileMessage>
 */
#[AsMessageHandler]
class CodeRedeemProfileHandler extends AbstractProfileTaskMessageHandler
{
    /**
     * Expected outcomes that will never succeed for this profile and need no action from the user: the code is marked
     * as processed without any notification. Meanings from the API messages and genshin.py (genshin/errors.py); the
     * ones not seen in the API answers yet are marked as such.
     */
    private const array SILENT_RETCODES = [
        -2001, // Code expired (genshin.py, not seen yet)
        -2003, // Invalid code
        -2004, // Invalid code (genshin.py, not seen yet)
        -2006, // Code reached its usage limit (genshin.py, not seen yet)
        -2008, // Code not available in the account's region
        -2011, // Game level too low (genshin.py, not seen yet)
        -2017, // Already claimed by this account
        -2018, // Already claimed by this account
        -2021, // Game level too low (genshin.py, not seen yet)
    ];

    /**
     * Errors that will never succeed on future attempts for this profile, but whose meaning is uncertain: the code is
     * marked as processed and the user gets a failure notification with the redemption link, to retry by hand.
     */
    private const array TERMINAL_RETCODES = [
        -2014, // Code not activated (genshin.py, not seen yet): it might be "not active yet"
        -2015, // Invalid server/region (no source, not seen yet)
    ];

    /**
     * Account redemption cooldown (genshin.py; hoyolab-auto waits and retries it), shared with manual redemptions.
     */
    private const int COOLDOWN_RETCODE = -2016;

    /** Refusals of a code before the user is told: the attempts of one message (max_retries of hoyoverse_redeem) */
    private const int REFUSALS_BEFORE_NOTIFYING = 3;

    /** After a refusal the next batch runs leave the code alone for the time between two runs of update_cookie */
    private const int REFUSED_PENDING_SECONDS = 4 * 3600;

    /** Without an answer the code is tried until it leaves the list: the user is told once, while it can still be redeemed */
    private const int SILENCE_BEFORE_NOTIFYING_SECONDS = 2 * 3600;

    private ?CacheItemPoolInterface $cache = null;

    public function getCache(): CacheItemPoolInterface
    {
        return $this->cache;
    }

    #[Required]
    public function setCache(
        #[Target('hoyoverse.redemption_history.cache')]
        CacheItemPoolInterface $cache
    ): void
    {
        $this->cache = $cache;
    }

    private GameProfileEmbedFactory $embedFactory;

    #[Required]
    public function setEmbedFactory(GameProfileEmbedFactory $embedFactory): void
    {
        $this->embedFactory = $embedFactory;
    }

    private CodeRedeemThrottle $throttle;

    #[Required]
    public function setThrottle(CodeRedeemThrottle $throttle): void
    {
        $this->throttle = $throttle;
    }

    public function __invoke(CodeRedeemProfileMessage $message): void
    {
        $this->handleProfile($message);
    }

    protected function processProfile(
        GameInterface $gameService,
        RuntimeAccountData $accountData,
        ProfileTaskMessageInterface $message
    ): void
    {
        if (!$gameService instanceof HasAutoCodeRedemptionInterface) {
            return;
        }

        $profileId = $accountData->getGameProfile()->getId();
        $redeemableCode = $message->getRedeemableCode();

        $redeemedKey = sprintf('redeemed_%d_%s', $profileId, $redeemableCode->getCode());
        $pendingKey = sprintf('pending_%d_%s', $profileId, $redeemableCode->getCode());
        $failuresKey = sprintf('failures_%d_%s', $profileId, $redeemableCode->getCode());
        $unansweredKey = sprintf('unanswered_%d_%s', $profileId, $redeemableCode->getCode());

        // Exit immediately if this code was already processed previously
        if ($this->getCache()->hasItem($redeemedKey)) {
            $this->getCache()->deleteItem($pendingKey);
            return;
        }

        try {
            $this->throttle->redeem($gameService, $accountData, $redeemableCode);

            // Persist successful redemption permanently and release the pending lock
            $this->markAsRedeemed($redeemedKey);
            $this->getCache()->deleteItems([$pendingKey, $failuresKey, $unansweredKey]);

            $notification = $this->embedFactory->create($accountData->getGameProfile(), "Code Redeem")
                ->setDescription("Code Successfully Redeemed!")
                ->addField("Code", $redeemableCode->getCode(), icon: "💰", inline: true)
                ->addField("Rewards", implode("\n", $redeemableCode->getRewards()) ?: 'Rewards unknown', inline: true);

            $this->sendNotificationToAccountData($accountData, $notification);

        } catch (CodeRedeemFailedException $e) {
            $retcode = $e->getHoyolabRetcode();

            if (in_array($retcode, self::SILENT_RETCODES, true)) {
                $this->markAsRedeemed($redeemedKey);
                $this->getCache()->deleteItems([$pendingKey, $failuresKey, $unansweredKey]);

                $profile = $accountData->getGameProfile();
                $this->logger->info(sprintf(
                    '(%s) %s skipped code %s: %s (%d)',
                    $profile->getGameUid(),
                    $profile->getNickname(),
                    $redeemableCode->getCode(),
                    $e->getHoyolabMessage(),
                    $retcode
                ));
                return;
            }

            // Cooldown, or no answer from HoYoverse (network, HTTP error): Messenger retries the message and, if every
            // attempt fails, the next batch run queues the code again (it is not marked as processed). Game maintenance:
            // the base handler ends the task and the next batch run queues the code again
            if ($retcode === null || $retcode === self::COOLDOWN_RETCODE || $e->isMaintenance()) {
                $this->notifyLongSilence($gameService, $accountData, $redeemableCode, $unansweredKey);
                $this->getCache()->deleteItem($pendingKey);
                throw $e;
            }

            if (in_array($retcode, self::TERMINAL_RETCODES, true)) {
                $this->markAsRedeemed($redeemedKey);
                $this->getCache()->deleteItems([$pendingKey, $failuresKey, $unansweredKey]);

                $notification = $this->embedFactory->create($accountData->getGameProfile(), "Code Redeem")
                    ->setDescription("Code Redeem Failed! ({$e->getHoyolabMessage()} {$e->getHoyolabRetcode()})")
                    ->addField("Code", "[{$redeemableCode->getCode()}]({$gameService->getRedemptionLink()}?code={$redeemableCode->getCode()})", icon: "💰", inline: true);

                $this->sendNotificationToAccountData($accountData, $notification);
                return;
            }

            // Any other refusal: Messenger tries again now, and a batch run after some hours. The user is told once, when
            // the attempts of a message have all been refused
            $pending = $this->getCache()->getItem($pendingKey)->set(true)->expiresAfter(self::REFUSED_PENDING_SECONDS);
            $this->getCache()->save($pending);

            $this->getCache()->deleteItem($unansweredKey);

            $failures = $this->getCache()->getItem($failuresKey);
            $count = (int) $failures->get() + 1;
            $this->getCache()->save($failures->set($count));

            if ($count === self::REFUSALS_BEFORE_NOTIFYING) {
                $notification = $this->embedFactory->create($accountData->getGameProfile(), "Code Redeem")
                    ->setDescription("Code Redeem Failed! ({$e->getHoyolabMessage()} {$retcode})")
                    ->addField("Code", "[{$redeemableCode->getCode()}]({$gameService->getRedemptionLink()}?code={$redeemableCode->getCode()})", icon: "💰", inline: true)
                    ->addField("Rewards", implode("\n", $redeemableCode->getRewards()) ?: 'Rewards unknown', inline: true);

                $this->sendNotificationToAccountData($accountData, $notification);
            }

            throw $e;
        } catch (\Throwable $e) {
            // Ensure pending lock is released on transport, connection, or database errors
            $this->getCache()->deleteItem($pendingKey);
            throw $e;
        }
    }

    /**
     * Tells the user, once, about a code that HoYoverse has not taken since the first of a series of attempts.
     */
    private function notifyLongSilence(
        HasAutoCodeRedemptionInterface $gameService,
        RuntimeAccountData $accountData,
        RedeemableCode $redeemableCode,
        string $unansweredKey
    ): void
    {
        $now = $this->embedFactory->now()->getTimestamp();
        $since = $this->getCache()->getItem($unansweredKey);
        if (!$since->isHit()) {
            $this->getCache()->save($since->set($now));

            return;
        }
        // False once the user has been told
        if ($since->get() === false || $now - $since->get() < self::SILENCE_BEFORE_NOTIFYING_SECONDS) {
            return;
        }

        $notification = $this->embedFactory->create($accountData->getGameProfile(), "Code Redeem")
            ->setDescription("Code Not Redeemed Yet\nHoYoverse has not accepted it for 2 hours. The site keeps trying until the code expires: use the link to redeem it by hand.")
            ->addField("Code", "[{$redeemableCode->getCode()}]({$gameService->getRedemptionLink()}?code={$redeemableCode->getCode()})", icon: "💰", inline: true)
            ->addField("Rewards", implode("\n", $redeemableCode->getRewards()) ?: 'Rewards unknown', inline: true);

        $this->sendNotificationToAccountData($accountData, $notification);
        $this->getCache()->save($since->set(false));
    }

    private function markAsRedeemed(string $cacheKey): void
    {
        $item = $this->getCache()->getItem($cacheKey);
        $item->set(true);
        // Persist indefinitely without expiration
        $this->getCache()->save($item);
    }
}
