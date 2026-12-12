<?php

namespace App\HoyoverseBundle\Service\Pull;

use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\GamesBundle\Service\AbstractPullTopicProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The pull progress topics of the user's Hoyoverse game profiles, for the site's Mercure cookie (see
 * AbstractPullTopicProvider).
 */
class PullTopicProvider extends AbstractPullTopicProvider
{
    /**
     * @param array<string, string> $providers
     */
    public function __construct(
        EntityManagerInterface $entityManager,
        PullOperationTracker   $tracker,
        #[Autowire(param: 'games.providers')]
        array                  $providers,
    ) {
        parent::__construct($entityManager, $tracker, $providers);
    }

    protected function providerKey(): string
    {
        return 'hoyoverse';
    }

    protected function profileClass(): string
    {
        return HoyoverseGameProfile::class;
    }
}
