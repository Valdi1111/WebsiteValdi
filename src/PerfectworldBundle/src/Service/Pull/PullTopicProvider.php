<?php

namespace App\PerfectworldBundle\Service\Pull;

use App\GamesBundle\Service\AbstractPullTopicProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The Perfectworld pull progress topic of the user, for the site's Mercure cookie (see AbstractPullTopicProvider).
 */
class PullTopicProvider extends AbstractPullTopicProvider
{
    /**
     * @param array<string, string> $providers
     */
    public function __construct(
        PullOperationTracker $tracker,
        #[Autowire(param: 'games.providers')]
        array                $providers,
    ) {
        parent::__construct($tracker, $providers);
    }

    protected function providerKey(): string
    {
        return 'perfectworld';
    }
}
