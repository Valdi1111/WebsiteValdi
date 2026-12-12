<?php

namespace App\HoyoverseBundle\MessageHandler\Profile;

use App\HoyoverseBundle\Exception\CodeRedeemFailedException;
use App\HoyoverseBundle\Message\Profile\CodeRedeemProfileMessage;
use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\Game\HasAutoCodeRedemptionInterface;
use App\HoyoverseBundle\Model\RuntimeAccountData;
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
    private const float RATE_LIMIT_SECONDS = 6.0;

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

        // Exit immediately if this code was already processed previously
        if ($this->getCache()->hasItem($redeemedKey)) {
            $this->getCache()->deleteItem($pendingKey);
            return;
        }

        // Apply rate limiting per game service to protect endpoints from anti-bot triggers
        $rateLimitKey = sprintf('last_redeem_timestamp_%s', $accountData->getGameProfile()->getGameId());
        $this->waitRateLimit($rateLimitKey);

        try {
            $gameService->redeemCode($accountData, $redeemableCode);

            // Persist successful redemption permanently and release the pending lock
            $this->markAsRedeemed($redeemedKey);
            $this->getCache()->deleteItem($pendingKey);

            $notification = $this->embedFactory->create($accountData->getGameProfile(), "Code Redeem")
                ->setDescription("Code Successfully Redeemed!")
                ->addField("Code", $redeemableCode->getCode(), icon: "💰", inline: true)
                ->addField("Rewards", implode("\n", $redeemableCode->getRewards()), inline: true);

            $this->sendNotificationToAccountData($accountData, $notification);

        } catch (CodeRedeemFailedException $e) {
            $retcode = $e->getHoyolabRetcode();

            if (in_array($retcode, self::SILENT_RETCODES, true)) {
                $this->markAsRedeemed($redeemedKey);
                $this->getCache()->deleteItem($pendingKey);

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

            // Cooldown: no notification, Messenger retries the message and, if every attempt fails, the next batch run
            // queues the code again (it is not marked as processed). Game maintenance: no notification either, the base
            // handler ends the task and the next batch run queues the code again
            if ($retcode === self::COOLDOWN_RETCODE || $e->isMaintenance()) {
                $this->getCache()->deleteItem($pendingKey);
                throw $e;
            }

            if (in_array($retcode, self::TERMINAL_RETCODES, true)) {
                $this->markAsRedeemed($redeemedKey);
                $this->getCache()->deleteItem($pendingKey);

                $notification = $this->embedFactory->create($accountData->getGameProfile(), "Code Redeem")
                    ->setDescription("Code Redeem Failed! ({$e->getHoyolabMessage()} {$e->getHoyolabRetcode()})")
                    ->addField("Code", "[{$redeemableCode->getCode()}]({$gameService->getRedemptionLink()}?code={$redeemableCode->getCode()})", icon: "💰", inline: true);

                $this->sendNotificationToAccountData($accountData, $notification);
                return;
            }

            // Transient error: release pending lock so Messenger retry strategy can handle it
            $this->getCache()->deleteItem($pendingKey);

            $notification = $this->embedFactory->create($accountData->getGameProfile(), "Code Redeem")
                ->setDescription("Code Redeem Failed! ({$e->getHoyolabMessage()} {$e->getHoyolabRetcode()})")
                ->addField("Code", "[{$redeemableCode->getCode()}]({$gameService->getRedemptionLink()}?code={$redeemableCode->getCode()})", icon: "💰", inline: true)
                ->addField("Rewards", implode("\n", $redeemableCode->getRewards()), inline: true);
            // TODO possibile pulsante di retry?

            $this->sendNotificationToAccountData($accountData, $notification);
            throw $e;
        } catch (\Throwable $e) {
            // Ensure pending lock is released on transport, connection, or database errors
            $this->getCache()->deleteItem($pendingKey);
            throw $e;
        } finally {
            // Track the completion timestamp to guarantee RATE_LIMIT_SECONDS before the next call
            $this->updateRateLimitTimestamp($rateLimitKey);
        }
    }

    /**
     * Enforces an interval of at least RATE_LIMIT_SECONDS between consecutive API calls.
     */
    private function waitRateLimit(string $rateLimitKey): void
    {
        $item = $this->getCache()->getItem($rateLimitKey);

        if ($item->isHit()) {
            $lastTimestamp = (float) $item->get();
            $elapsed = microtime(true) - $lastTimestamp;

            if ($elapsed < self::RATE_LIMIT_SECONDS) {
                $waitTimeMicroseconds = (int) ((self::RATE_LIMIT_SECONDS - $elapsed) * 1_000_000);
                usleep($waitTimeMicroseconds);
            }
        }
    }

    private function updateRateLimitTimestamp(string $rateLimitKey): void
    {
        $item = $this->getCache()->getItem($rateLimitKey);
        $item->set(microtime(true));
        $item->expiresAfter(60);
        $this->getCache()->save($item);
    }

    private function markAsRedeemed(string $cacheKey): void
    {
        $item = $this->getCache()->getItem($cacheKey);
        $item->set(true);
        // Persist indefinitely without expiration
        $this->getCache()->save($item);
    }
}
