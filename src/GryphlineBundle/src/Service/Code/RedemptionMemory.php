<?php

namespace App\GryphlineBundle\Service\Code;

use App\GamesBundle\Model\Code\RedeemCode;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * What the site remembers of the redemptions of a profile: the codes not to send to Gryphline again, and whether a message
 * is waiting in the queue.
 */
class RedemptionMemory
{
    /** In case the worker stops before it deletes the key, as for the codes of HoYoverse */
    private const int QUEUED_SECONDS = 1800;

    public function __construct(
        #[Target('gryphline.code_notifications.cache')]
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * @param list<RedeemCode> $codes
     *
     * @return list<RedeemCode>
     */
    public function findNew(int $profileId, array $codes): array
    {
        return array_values(array_filter($codes, fn (RedeemCode $code): bool => !$this->cache->hasItem(self::getKey($profileId, $code))));
    }

    /**
     * @param int|null $seconds null for ever
     */
    public function addProcessed(int $profileId, RedeemCode $code, ?int $seconds = null): void
    {
        $this->cache->save($this->cache->getItem(self::getKey($profileId, $code))->set(true)->expiresAfter($seconds));
    }

    public function isQueued(int $profileId): bool
    {
        return $this->cache->hasItem(self::getQueuedKey($profileId));
    }

    public function setQueued(int $profileId): void
    {
        $this->cache->save($this->cache->getItem(self::getQueuedKey($profileId))->set(true)->expiresAfter(self::QUEUED_SECONDS));
    }

    public function removeQueued(int $profileId): void
    {
        $this->cache->deleteItem(self::getQueuedKey($profileId));
    }

    private static function getQueuedKey(int $profileId): string
    {
        return sprintf('pending_%d', $profileId);
    }

    private static function getKey(int $profileId, RedeemCode $code): string
    {
        return sprintf('processed_%d_%s', $profileId, rawurlencode($code->code));
    }
}
