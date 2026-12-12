<?php

namespace App\PerfectworldBundle\Service\Pull;

use App\CoreBundle\Service\Mercure\QuickHub;
use App\GamesBundle\Service\AbstractPullOperationTracker;
use App\PerfectworldBundle\Repository\PerfectworldGameProfileRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Mercure\HubInterface;

class PullOperationTracker extends AbstractPullOperationTracker
{
    public function __construct(
        #[Target('perfectworld.pull_import_status.cache')]
        CacheItemPoolInterface $cachePool,
        // Short timeouts: a hub that hangs must not hold the import (see the CoreBundle Mercure README)
        #[Autowire(service: QuickHub::class)]
        HubInterface $mercureHub,
        #[Autowire(param: 'games.domain_name')]
        ?string $gamesDomain = null,
        #[Target('perfectworld')]
        ?LoggerInterface $logger = null,
        private readonly ?PerfectworldGameProfileRepository $profileRepository = null,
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

    protected function getProviderKey(): string
    {
        return 'perfectworld';
    }
}
