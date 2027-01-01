<?php

namespace App\HoyoverseBundle\Service\Pull;

use App\GamesBundle\Service\AbstractPullOperationTracker;
use App\HoyoverseBundle\Exception\ConfigurationException;
use App\HoyoverseBundle\Exception\HoyolabException;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Mercure\HubInterface;

class PullOperationTracker extends AbstractPullOperationTracker
{
    public function __construct(
        #[Target('hoyoverse.pull_import_status.cache')]
        CacheItemPoolInterface $cachePool,
        HubInterface $mercureHub,
        #[Autowire(param: 'games.domain_name')]
        ?string $gamesDomain = null,
        #[Target('hoyoverse')]
        ?LoggerInterface $logger = null,
        ?HoyoverseGameProfileRepository $profileRepository = null,
        ?ClockInterface $clock = null,
    ) {
        parent::__construct($cachePool, $mercureHub, $gamesDomain, $logger, $profileRepository, $clock);
    }

    protected function getProviderKey(): string
    {
        return 'hoyoverse';
    }

    protected static function isForTheUser(\Throwable $e): bool
    {
        return $e instanceof HoyolabException || $e instanceof ConfigurationException || parent::isForTheUser($e);
    }
}
