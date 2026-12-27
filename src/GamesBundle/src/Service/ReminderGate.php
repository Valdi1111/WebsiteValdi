<?php

namespace App\GamesBundle\Service;

use App\GamesBundle\Model\Game\GameProfileInterface;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Makes the reminders that check every 30 or 60 minutes notify once, not at every check until the player acts.
 *
 * After a notification the reminder of that profile is blocked while the watched amount stays or grows. A check that
 * finds it lower than the previous check did, or no longer due, arms the reminder again: the next check that finds it
 * due notifies. A change of its switch or threshold arms it too, and so does a manual run (AbstractTaskCommand).
 * A change of the notification platforms of the profile arms all its reminders: a reminder is blocked even when no
 * platform was selected and nothing was sent.
 *
 * A block is a cache entry with the last amount seen, without expiry. The filesystem pools are under var/share, which
 * neither a deploy nor cache:clear removes.
 */
#[AsDoctrineListener(event: Events::postUpdate)]
class ReminderGate
{
    public const string STAMINA = 'stamina';
    public const string EXPEDITION = 'expedition';
    public const string REALM_CURRENCY = 'realm_currency';
    public const string SHOP_STATUS = 'shop_status';

    /** Settings of the game profiles => their reminder */
    private const array SETTINGS = [
        'staminaCheck' => self::STAMINA,
        'staminaThreshold' => self::STAMINA,
        'expeditionsCheck' => self::EXPEDITION,
        'realmCurrencyCheck' => self::REALM_CURRENCY,
        'realmCurrencyThreshold' => self::REALM_CURRENCY,
        'shopStatusCheck' => self::SHOP_STATUS,
    ];

    public function __construct(
        #[Target('games.reminders.cache')]
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * Whether this check must notify. When it does, the caller sends the notification and then calls markNotified().
     *
     * @param string   $reminder Name of the task of the reminder, as in <provider>.tasks
     * @param bool     $due      Whether the reminder has something to tell (threshold reached, everything finished)
     * @param int|null $amount   Watched amount, or any fixed number for a reminder without one. Null when the notes
     *                           do not report it (as during a HoYoLAB outage): nothing is sent and nothing changes
     */
    public function shouldNotify(GameProfileInterface $profile, string $reminder, bool $due, ?int $amount): bool
    {
        if ($amount === null) {
            return false;
        }

        $item = $this->cache->getItem(self::getKey($profile, $reminder));
        if (!$item->isHit()) {
            return $due;
        }

        if (!$due || $amount < $item->get()) {
            $this->rearm($profile, $reminder);
        } else {
            $this->markNotified($profile, $reminder, $amount);
        }

        return false;
    }

    /**
     * Blocks the reminder, from this amount on.
     */
    public function markNotified(GameProfileInterface $profile, string $reminder, int $amount): void
    {
        $this->cache->save($this->cache->getItem(self::getKey($profile, $reminder))->set($amount));
    }

    /**
     * Lets the next check notify. The name of any other task does nothing.
     */
    public function rearm(GameProfileInterface $profile, string $reminder): void
    {
        $this->cache->deleteItem(self::getKey($profile, $reminder));
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $profile = $args->getObject();
        if (!$profile instanceof GameProfileInterface) {
            return;
        }

        $changes = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($profile);
        $reminders = isset($changes['active']) || isset($changes['notificationPlatforms']) ? self::SETTINGS : array_intersect_key(self::SETTINGS, $changes);
        foreach (array_unique($reminders) as $reminder) {
            $this->rearm($profile, $reminder);
        }
    }

    /**
     * Profile ids are unique only within a provider, game biz across all of them.
     */
    private static function getKey(GameProfileInterface $profile, string $reminder): string
    {
        return sprintf('%s_%s_%d', $reminder, $profile->getGameBiz(), $profile->getId());
    }
}
