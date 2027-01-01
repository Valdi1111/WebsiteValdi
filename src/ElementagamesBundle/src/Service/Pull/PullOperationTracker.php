<?php

namespace App\ElementagamesBundle\Service\Pull;

use App\ElementagamesBundle\Repository\ElementagamesGameProfileRepository;
use App\GamesBundle\Service\AbstractPullOperationTracker;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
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
        ?ElementagamesGameProfileRepository $profileRepository = null,
        ?ClockInterface $clock = null,
    ) {
        parent::__construct($cachePool, $mercureHub, $gamesDomain, $logger, $profileRepository, $clock);
    }

    protected function getProviderKey(): string
    {
        return 'elementagames';
    }
}
