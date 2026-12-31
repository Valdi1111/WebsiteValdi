<?php

namespace App\MangaBundle\Service\Live;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Tells the open pages of the manga which covers were made (private Mercure updates on MangaTopics).
 *
 * Called after the change is saved. A hub that is down is logged and never fails the operation.
 */
class LivePublisher
{
    public function __construct(
        private readonly HubInterface    $hub,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<int> $series the ones with a cover, of theirs or of their parts, that was not there before
     */
    public function covers(array $series): void
    {
        try {
            $this->hub->publish(new Update(MangaTopics::CHANGES, json_encode(['type' => 'covers', 'series' => $series], JSON_THROW_ON_ERROR), true));
        } catch (\Throwable $e) {
            $this->logger->warning('A Mercure update of the manga could not be published: {error}', ['error' => $e->getMessage()]);
        }
    }
}
