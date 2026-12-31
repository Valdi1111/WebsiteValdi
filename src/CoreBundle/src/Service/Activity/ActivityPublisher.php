<?php

namespace App\CoreBundle\Service\Activity;

use App\CoreBundle\Model\Activity\ActivitySite;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Tells how an operation goes on: writes it in the ActivityLog, for the pages that are opened later, and tells the open
 * ones with a private Mercure update on the topic of the site.
 *
 * Called after the state is saved. A hub or a log that fails is logged, and never fails the operation.
 *
 * @phpstan-import-type Row from ActivityLog
 * @phpstan-import-type Group from ActivityLog
 */
class ActivityPublisher
{
    /**
     * Seconds between two updates for the steps of the same operation. A scan can be done with hundreds of series in a
     * second, and each step would be a request to the hub: one that hangs would hold the scan for each of them
     */
    private const float INTERVAL = 2;

    /** @var array<string, float> when the last update of each operation was sent, by its key */
    private array $told = [];

    public function __construct(
        private readonly ActivityLog     $log,
        private readonly HubInterface    $hub,
        private readonly ClockInterface  $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param Row         $row
     * @param list<Group> $groups see ActivityLog::save()
     * @param int         $ttl    see ActivityLog::save()
     * @param bool        $isStep it only went on: no update when another one was sent just before
     */
    public function tell(ActivitySite $site, array $row, array $groups, int $ttl, bool $isStep): void
    {
        try {
            if (!$this->log->save($site, $row, $groups, $ttl)) {
                return;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('The operation {key} could not be written for the panel: {error}', ['key' => $row['key'], 'error' => $e->getMessage()]);
        }
        if ($isStep && $this->now() - ($this->told[$row['key']] ?? 0) < self::INTERVAL) {
            return;
        }
        try {
            $this->hub->publish(new Update($site->topic(), json_encode(['type' => 'activity', 'activity' => $row], JSON_THROW_ON_ERROR), true));
        } catch (\Throwable $e) {
            $this->logger->warning('The Mercure update of the operation {key} could not be published: {error}', ['key' => $row['key'], 'error' => $e->getMessage()]);
        }
        // After it: a hub that hangs takes seconds
        $this->told[$row['key']] = $this->now();
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
