<?php

namespace App\ElementagamesBundle\Service\Pull;

use App\ElementagamesBundle\Repository\ElementagamesGameProfileRepository;
use App\GamesBundle\Service\AbstractPullOperationTracker;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Mercure\HubInterface;

/**
 * Pull imports of Elementa Games profiles: status in the elementagames.pull_import_status.cache pool, progress on the
 * owner's Mercure topic (https://games.<domain>/elementagames/users/{userId}/pulls/progress).
 */
class PullOperationTracker extends AbstractPullOperationTracker
{
    public function __construct(
        #[Target('elementagames.pull_import_status.cache')]
        CacheItemPoolInterface $cachePool,
        HubInterface $mercureHub,
        #[Autowire(param: 'games.domain_name')]
        ?string $gamesDomain = null,
        #[Target('elementagames')]
        ?LoggerInterface $logger = null,
        private readonly ?ElementagamesGameProfileRepository $profileRepository = null,
    ) {
        parent::__construct($cachePool, $mercureHub, $gamesDomain, $logger);
    }

    protected function getProfileOwnerId(int $profileId): ?int
    {
        try {
            return $this->profileRepository?->find($profileId)?->getAccount()?->getUser()?->getId();
        } catch (\Throwable) {
            // No owner: the operation is tracked all the same, and its pages read it when they poll
            return null;
        }
    }

    protected function getProfileRepository(): ?ElementagamesGameProfileRepository
    {
        return $this->profileRepository;
    }

    protected function getProviderKey(): string
    {
        return 'elementagames';
    }
}
