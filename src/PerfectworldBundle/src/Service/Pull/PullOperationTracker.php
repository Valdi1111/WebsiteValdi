<?php

namespace App\PerfectworldBundle\Service\Pull;

use App\GamesBundle\Service\AbstractPullOperationTracker;
use App\PerfectworldBundle\Repository\PerfectworldGameProfileRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Mercure\HubInterface;

class PullOperationTracker extends AbstractPullOperationTracker
{
    public function __construct(
        #[Target('perfectworld.pull_import_status.cache')]
        CacheItemPoolInterface $cachePool,
        HubInterface $mercureHub,
        #[Autowire(param: 'games.domain_name')]
        ?string $gamesDomain = null,
        #[Target('perfectworld')]
        ?LoggerInterface $logger = null,
        ?PerfectworldGameProfileRepository $profileRepository = null,
        ?ClockInterface $clock = null,
    ) {
        parent::__construct($cachePool, $mercureHub, $gamesDomain, $logger, $profileRepository, $clock);
    }

    protected function getProviderKey(): string
    {
        return 'perfectworld';
    }
}
