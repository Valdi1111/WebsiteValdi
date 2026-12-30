<?php

namespace App\MangaBundle\Service\Live;

use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Tells the open pages of the manga how the operations of the worker go on, and which covers were made (private Mercure
 * updates on MangaTopics).
 *
 * Called after the change is saved. A hub that is down is logged and never fails the operation: the pages also read the
 * state now and then.
 */
class LivePublisher
{
    /**
     * Seconds between two updates of the same operation. A scan can be done with hundreds of series in a second, and each
     * update is a request to the hub: one that hangs would hold the scan for each of them
     */
    private const float INTERVAL = 2;

    /** @var array<string, float> when the last update of each operation was sent */
    private array $sent = [];

    public function __construct(
        private readonly HubInterface    $hub,
        private readonly ClockInterface  $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param string               $key    of the operation, see OperationProgress
     * @param array<string, mixed> $state  as the API answers it
     * @param bool                 $isStep it only went on: left out when another one was told just before
     */
    public function operation(string $key, array $state, bool $isStep): void
    {
        if ($isStep && $this->now() - ($this->sent[$key] ?? 0) < self::INTERVAL) {
            return;
        }
        $this->publish(MangaTopics::OPERATIONS, ['type' => 'operation', 'key' => $key, 'operation' => $state]);
        // After it: a hub that hangs takes seconds
        $this->sent[$key] = $this->now();
    }

    /**
     * @param list<int> $series the ones with a cover, of theirs or of their parts, that was not there before
     */
    public function covers(array $series): void
    {
        $this->publish(MangaTopics::CHANGES, ['type' => 'covers', 'series' => $series]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function publish(string $topic, array $data): void
    {
        try {
            $this->hub->publish(new Update($topic, json_encode($data, JSON_THROW_ON_ERROR), true));
        } catch (\Throwable $e) {
            $this->logger->warning('A Mercure update of the manga ({type}) could not be published: {error}', ['type' => $data['type'], 'error' => $e->getMessage()]);
        }
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
