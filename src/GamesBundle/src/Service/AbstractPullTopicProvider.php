<?php

namespace App\GamesBundle\Service;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\Mercure\MercureTopicProviderInterface;

/**
 * The Mercure topic of the pull operations of one game provider for the site's authorization cookie (see
 * src/CoreBundle/src/Service/Mercure/README.md): the user's own topic (AbstractPullOperationTracker::getUserTopic()),
 * which gets the updates of every game profile of the user's accounts, when the user has the provider's role
 * (games.providers). One topic per user and provider: the cookie keeps the same size whatever the number of profiles,
 * and a user never receives the updates of another user's profiles.
 */
abstract class AbstractPullTopicProvider implements MercureTopicProviderInterface
{
    /**
     * @param array<string, string> $providers provider key => role (games.providers)
     */
    public function __construct(
        private readonly AbstractPullOperationTracker $tracker,
        private readonly array                        $providers,
    ) {
    }

    /** Key of the provider in games.providers ("gryphline") */
    abstract protected function providerKey(): string;

    public function topicsFor(User $user, array $roles): array
    {
        $role = $this->providers[$this->providerKey()] ?? null;
        if ($role === null || !in_array($role, $roles, true) || $user->getId() === null) {
            return [];
        }

        return [$this->tracker->getUserTopic((int) $user->getId())];
    }
}
