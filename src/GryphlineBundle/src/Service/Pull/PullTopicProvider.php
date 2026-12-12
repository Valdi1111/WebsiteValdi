<?php

namespace App\GryphlineBundle\Service\Pull;

use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GamesBundle\Service\AbstractPullTopicProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The pull progress topics of the user's Gryphline game profiles, for the site's Mercure cookie (see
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
        return 'gryphline';
    }

    protected function profileClass(): string
    {
        return GryphlineGameProfile::class;
    }
}
