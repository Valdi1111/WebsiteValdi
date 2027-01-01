<?php

namespace App\GryphlineBundle\Service\Code;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Whether a message with the codes of a profile is waiting in the queue.
 */
class RedemptionQueue
{
    /** In case the worker stops before it deletes the key, as for the codes of HoYoverse */
    private const int QUEUED_SECONDS = 1800;

    public function __construct(
        #[Target('gryphline.redeem_attempts.cache')]
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    public function has(int $profileId): bool
    {
        return $this->cache->hasItem(self::getKey($profileId));
    }

    public function add(int $profileId): void
    {
        $this->cache->save($this->cache->getItem(self::getKey($profileId))->set(true)->expiresAfter(self::QUEUED_SECONDS));
    }

    public function remove(int $profileId): void
    {
        $this->cache->deleteItem(self::getKey($profileId));
    }

    private static function getKey(int $profileId): string
    {
        return sprintf('pending_%d', $profileId);
    }
}
