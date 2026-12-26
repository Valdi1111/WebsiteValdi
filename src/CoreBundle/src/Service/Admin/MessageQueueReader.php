<?php

namespace App\CoreBundle\Service\Admin;

use App\CoreBundle\DependencyInjection\RedeliverTimeoutsPass;
use App\CoreBundle\Model\Admin\QueueView;
use App\CoreBundle\Model\Admin\RunningMessageView;
use App\CoreBundle\Model\Admin\WorkerView;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;

/**
 * Queues of the background jobs admin page (/api/admin/background-jobs), read from the table of the Doctrine transports
 * with the conditions of their Connection::createAvailableMessagesQueryBuilder().
 *
 * Relies on two facts: the queue_name of a transport is its name, and the transports store their dates in UTC, unlike
 * the default timezone of the site.
 */
class MessageQueueReader
{
    /** Default redeliver_timeout of the Doctrine transport, in seconds */
    private const int DEFAULT_REDELIVER_TIMEOUT = 3600;

    /**
     * @param array<string, int> $redeliverTimeouts seconds by transport, for the ones that do not use the default
     *                                              (RedeliverTimeoutsPass)
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly TransportRegistry $transports,
        private readonly ClockInterface $clock,
        private readonly array $redeliverTimeouts,
    ) {
    }

    /**
     * @param list<WorkerView>   $workers give the order of the queues
     * @param array<string, int> $failed  failed messages by queue
     *
     * @return list<QueueView>
     */
    public function getViews(array $workers, array $failed): array
    {
        $names = $this->transports->getQueueNames();
        $readNames = array_intersect(array_merge(...array_map(static fn (WorkerView $worker): array => $worker->queues, $workers)), $names);

        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $notDelivered = $this->countNotDelivered($now);
        $delivered = $this->findDelivered();

        return array_map(
            fn (string $name): QueueView => $this->createView($name, $now, $notDelivered[$name] ?? null, $delivered[$name] ?? [], $failed[$name] ?? 0),
            array_values(array_unique([...$readNames, ...$names])),
        );
    }

    /**
     * @param array{waiting: int|string, not_due: int|string, oldest_available_at: string}|null  $notDelivered
     * @param list<array{id: int|string, available_at: string, delivered_at: string}>           $delivered
     */
    private function createView(string $name, \DateTimeImmutable $now, ?array $notDelivered, array $delivered, int $failed): QueueView
    {
        $waiting = (int) ($notDelivered['waiting'] ?? 0);
        $waitingSince = $waiting > 0 ? [self::parseDate($notDelivered['oldest_available_at'])] : [];

        // A worker that is killed leaves its message as delivered: after this time the transport gives it to another one
        $redeliverLimit = $now->modify(sprintf('-%d seconds', $this->redeliverTimeouts[$name] ?? self::DEFAULT_REDELIVER_TIMEOUT));
        $running = [];
        foreach ($delivered as $row) {
            $deliveredAt = self::parseDate($row['delivered_at']);
            if ($deliveredAt < $redeliverLimit) {
                ++$waiting;
                $waitingSince[] = self::parseDate($row['available_at']);
            } elseif (($envelope = $this->transports->findMessage($name, $row['id'])) !== null) {
                $running[] = new RunningMessageView($envelope->getMessage()::class, $deliveredAt);
            }
        }

        return new QueueView(
            $name,
            $waiting,
            $waitingSince === [] ? null : min($waitingSince),
            (int) ($notDelivered['not_due'] ?? 0),
            $failed,
            $running,
        );
    }

    /**
     * @return array<string, array{waiting: int|string, not_due: int|string, oldest_available_at: string}> by queue
     */
    private function countNotDelivered(\DateTimeImmutable $now): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT queue_name,
                    SUM(CASE WHEN available_at <= :now THEN 1 ELSE 0 END) AS waiting,
                    SUM(CASE WHEN available_at > :now THEN 1 ELSE 0 END) AS not_due,
                    MIN(available_at) AS oldest_available_at
                FROM messenger_messages
                WHERE delivered_at IS NULL
                GROUP BY queue_name
                SQL,
            ['now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );

        return array_column($rows, null, 'queue_name');
    }

    /**
     * @return array<string, list<array{id: int|string, available_at: string, delivered_at: string}>> by queue, oldest first
     */
    private function findDelivered(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT id, queue_name, available_at, delivered_at
                FROM messenger_messages
                WHERE delivered_at IS NOT NULL
                ORDER BY delivered_at, id
                SQL,
        );

        $rowsByQueue = [];
        foreach ($rows as $row) {
            $rowsByQueue[$row['queue_name']][] = $row;
        }

        return $rowsByQueue;
    }

    private static function parseDate(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
    }
}
