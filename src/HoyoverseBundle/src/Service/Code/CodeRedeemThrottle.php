<?php

namespace App\HoyoverseBundle\Service\Code;

use App\HoyoverseBundle\Exception\CodeRedeemFailedException;
use App\HoyoverseBundle\Model\Game\HasAutoCodeRedemptionInterface;
use App\HoyoverseBundle\Model\RedeemableCode;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Lock\LockFactory;

/**
 * Redeems a code with at least INTERVAL seconds since the last redemption of the same game, to stay below the anti-bot
 * limits of HoYoverse. The automatic task, the chat command /redeem and the code page redeem codes in different processes:
 * the lock makes them wait for each other.
 */
class CodeRedeemThrottle
{
    public const float INTERVAL = 6.0;

    public function __construct(
        #[Target('hoyoverse.redemption_history.cache')]
        private readonly CacheItemPoolInterface $cache,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @throws CodeRedeemFailedException when HoYoverse refuses the code or cannot be reached
     */
    public function redeem(HasAutoCodeRedemptionInterface $gameService, RuntimeAccountData $accountData, RedeemableCode $code): void
    {
        $gameId = $accountData->getGameProfile()->getGameId();
        $timestampKey = sprintf('last_redeem_timestamp_%s', $gameId);

        $lock = $this->lockFactory->createLock(sprintf('hoyoverse_redeem_%s', $gameId));
        $lock->acquire(true);
        try {
            $last = $this->cache->getItem($timestampKey);
            if ($last->isHit()) {
                $elapsed = $this->now() - (float) $last->get();
                if ($elapsed < self::INTERVAL) {
                    $this->clock->sleep(self::INTERVAL - $elapsed);
                }
            }

            try {
                $gameService->redeemCode($accountData, $code);
            } finally {
                $this->cache->save($this->cache->getItem($timestampKey)->set($this->now())->expiresAfter(60));
            }
        } finally {
            $lock->release();
        }
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
