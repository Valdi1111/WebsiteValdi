<?php

namespace App\CoreBundle\EventSubscriber;

use App\CoreBundle\Service\Mercure\MercureCookie;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Clears the Mercure authorization cookie at logout (see src/CoreBundle/src/Service/Mercure/README.md). A JWT given
 * before stays valid until it expires (at most MercureCookie::LIFETIME), and an open connection lasts until the hub
 * closes it: the browser no longer sends the cookie, but the hub cannot be told to forget it.
 */
#[AsEventListener(LogoutEvent::class)]
readonly class MercureLogoutListener
{
    public function __construct(private MercureCookie $cookie)
    {
    }

    public function __invoke(LogoutEvent $event): void
    {
        $this->cookie->clear($event->getRequest());
    }
}
