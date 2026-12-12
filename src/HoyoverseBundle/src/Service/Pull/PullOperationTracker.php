<?php

namespace App\HoyoverseBundle\Service\Pull;

use App\CoreBundle\Service\Mercure\QuickHub;
use App\GamesBundle\Service\AbstractPullOperationTracker;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Mercure\HubInterface;

class PullOperationTracker extends AbstractPullOperationTracker
{
    public function __construct(
        #[Target('hoyoverse.pull_import_status.cache')]
        CacheItemPoolInterface $cachePool,
        // Short timeouts: a hub that hangs must not hold the import (see the CoreBundle Mercure README)
        #[Autowire(service: QuickHub::class)]
        HubInterface $mercureHub,
        #[Autowire(param: 'games.domain_name')]
        ?string $gamesDomain = null,
        #[Target('hoyoverse')]
        ?LoggerInterface $logger = null,
        private readonly ?HoyoverseGameProfileRepository $profileRepository = null,
    ) {
        parent::__construct($cachePool, $mercureHub, $gamesDomain, $logger);
    }

    protected function getProfileOwnerId(int $profileId): ?int
    {
        return $this->profileRepository?->find($profileId)?->getAccount()?->getUser()?->getId();
    }

    protected function getProviderKey(): string
    {
        return 'hoyoverse';
    }
}
