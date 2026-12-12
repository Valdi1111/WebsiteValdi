<?php

namespace App\GamesBundle\Service;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\Mercure\MercureTopicProviderInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The Mercure topics of the pull operations of one game provider for the site's authorization cookie (see
 * src/CoreBundle/src/Service/Mercure/README.md): the progress topic of every game profile of the user's own accounts
 * (AbstractPullOperationTracker::getProfileTopic()), when the user has the provider's role (games.providers). A topic
 * per profile, never a template: a template would also match the profiles of other users.
 *
 * Droppable: the pulls page polls when the overview gives it no topic (the cookie grew too big).
 */
abstract class AbstractPullTopicProvider implements MercureTopicProviderInterface
{
    /**
     * @param array<string, string> $providers provider key => role (games.providers)
     */
    public function __construct(
        private readonly EntityManagerInterface       $entityManager,
        private readonly AbstractPullOperationTracker $tracker,
        private readonly array                        $providers,
    ) {
    }

    /** Key of the provider in games.providers ("gryphline") */
    abstract protected function providerKey(): string;

    /**
     * The game profile entity: it has an "account", whose "user" owns it
     *
     * @return class-string
     */
    abstract protected function profileClass(): string;

    public function topicsFor(User $user, array $roles): array
    {
        $role = $this->providers[$this->providerKey()] ?? null;
        if ($role === null || !in_array($role, $roles, true) || $user->getId() === null) {
            return [];
        }

        $ids = $this->entityManager
            ->createQuery(sprintf('SELECT p.id FROM %s p JOIN p.account a WHERE a.user = :user ORDER BY p.id ASC', $this->profileClass()))
            ->setParameter('user', $user->getId())
            ->getSingleColumnResult();

        return array_map(fn(int|string $id): string => $this->tracker->getProfileTopic((int) $id), $ids);
    }

    public function canBeDropped(): bool
    {
        return true;
    }
}
