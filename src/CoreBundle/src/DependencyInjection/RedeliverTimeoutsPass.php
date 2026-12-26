<?php

namespace App\CoreBundle\DependencyInjection;

use App\CoreBundle\Service\Admin\MessageQueueReader;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Gives MessageQueueReader the redeliver_timeout of the transports that set one: a Doctrine transport does not expose
 * its options.
 */
final class RedeliverTimeoutsPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $timeouts = [];
        foreach ($container->findTaggedServiceIds('messenger.receiver') as $id => $tags) {
            $options = $container->getDefinition($id)->getArguments()[1] ?? [];
            if (isset($options['redeliver_timeout'])) {
                $timeouts[$tags[0]['alias']] = $options['redeliver_timeout'];
            }
        }

        $container->getDefinition(MessageQueueReader::class)->setArgument('$redeliverTimeouts', $timeouts);
    }
}
