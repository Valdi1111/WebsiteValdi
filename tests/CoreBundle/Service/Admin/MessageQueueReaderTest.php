<?php

namespace App\Tests\CoreBundle\Service\Admin;

use App\CoreBundle\Model\Admin\QueueView;
use App\CoreBundle\Model\Admin\RunningMessageView;
use App\CoreBundle\Model\Admin\WorkerView;
use App\CoreBundle\Service\Admin\MessageQueueReader;
use App\CoreBundle\Service\Admin\TransportRegistry;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;

class MessageQueueReaderTest extends TestCase
{
    private const string NOW = '2026-07-20 12:00:00';

    private string $timezone;

    protected function setUp(): void
    {
        // As the server: the table holds UTC dates, two hours behind in summer
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Rome');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
    }

    /**
     * @param list<array<string, mixed>> $notDelivered     rows of the statement that counts them by queue
     * @param list<array<string, mixed>> $delivered        rows of the messages given to a worker
     * @param array<int, Envelope>       $messages         stored messages by id
     * @param array<string, int>         $redeliverTimeouts
     */
    private function createReader(array $notDelivered = [], array $delivered = [], array $messages = [], array $redeliverTimeouts = []): MessageQueueReader
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(
            function (string $sql, array $params = [], array $types = []) use ($notDelivered, $delivered): array {
                if (!str_contains($sql, 'delivered_at IS NULL')) {
                    return $delivered;
                }
                // DBAL writes the digits of the date without converting its timezone
                $this->assertSame(['now' => Types::DATETIME_IMMUTABLE], $types);
                $this->assertSame(self::NOW, $params['now']->format('Y-m-d H:i:s'));

                return $notDelivered;
            },
        );
        $transports = $this->createStub(TransportRegistry::class);
        $transports->method('getQueueNames')->willReturn(['core_chat', 'core_async', 'anime_episode_download']);
        $transports->method('findMessage')->willReturnCallback(static fn (string $transport, int $id): ?Envelope => $messages[$id] ?? null);

        return new MessageQueueReader($connection, $transports, new MockClock(self::NOW.' UTC', 'Europe/Rome'), $redeliverTimeouts);
    }

    /**
     * @param list<QueueView> $views
     */
    private static function view(array $views, string $name): QueueView
    {
        return array_column($views, null, 'name')[$name];
    }

    public function testCountsTheMessagesThatWaitAndTheOnesNotDueYet(): void
    {
        $views = $this->createReader([
            ['queue_name' => 'core_async', 'waiting' => '3', 'not_due' => '1', 'oldest_available_at' => '2026-07-20 11:50:00'],
            // Nothing waits: its oldest date is the one of a delayed message
            ['queue_name' => 'core_chat', 'waiting' => '0', 'not_due' => '2', 'oldest_available_at' => '2026-07-20 12:05:00'],
            // A failure transport, not a queue
            ['queue_name' => 'failed', 'waiting' => '4', 'not_due' => '0', 'oldest_available_at' => '2026-07-01 00:00:00'],
        ])->getViews([], ['core_async' => 2, '' => 1]);

        $this->assertEquals([
            new QueueView('core_chat', 0, null, 2, 0, []),
            new QueueView('core_async', 3, new \DateTimeImmutable('2026-07-20T11:50:00Z'), 1, 2, []),
            new QueueView('anime_episode_download', 0, null, 0, 0, []),
        ], $views);
        $this->assertSame('2026-07-20T11:50:00+00:00', $views[1]->oldestWaitingAt->format(DATE_ATOM));
    }

    public function testListsTheRunningMessagesWithTheirClass(): void
    {
        $views = $this->createReader(delivered: [
            ['id' => 1, 'queue_name' => 'core_async', 'available_at' => '2026-07-20 11:00:00', 'delivered_at' => '2026-07-20 11:30:00'],
            ['id' => 2, 'queue_name' => 'core_async', 'available_at' => '2026-07-20 11:59:00', 'delivered_at' => '2026-07-20 11:59:30'],
            // Handled between the two reads
            ['id' => 3, 'queue_name' => 'core_async', 'available_at' => '2026-07-20 11:59:50', 'delivered_at' => '2026-07-20 11:59:59'],
        ], messages: [
            1 => new Envelope(new \stdClass()),
            2 => MessageDecodingFailedException::wrap(['body' => 'S3cret'], 'Could not decode the envelope'),
        ])->getViews([], []);

        $this->assertEquals(new QueueView('core_async', 0, null, 0, 0, [
            new RunningMessageView('stdClass', new \DateTimeImmutable('2026-07-20T11:30:00Z')),
            new RunningMessageView(MessageDecodingFailedException::class, new \DateTimeImmutable('2026-07-20T11:59:30Z')),
        ]), self::view($views, 'core_async'));
    }

    public function testAMessageOfAKilledWorkerWaitsAgainAfterTheRedeliverTimeoutOfItsQueue(): void
    {
        $row = ['id' => 1, 'available_at' => '2026-07-20 10:00:00'];
        $views = $this->createReader(
            [['queue_name' => 'core_async', 'waiting' => '1', 'not_due' => '0', 'oldest_available_at' => '2026-07-20 11:50:00']],
            [
                ['queue_name' => 'core_async', 'delivered_at' => '2026-07-20 10:59:59'] + $row,
                ['queue_name' => 'core_chat', 'delivered_at' => '2026-07-20 11:00:00'] + $row,
                ['queue_name' => 'anime_episode_download', 'delivered_at' => '2026-07-20 11:29:59'] + $row,
            ],
            [1 => new Envelope(new \stdClass())],
            ['anime_episode_download' => 1800],
        )->getViews([], []);

        $waitingSince = new \DateTimeImmutable('2026-07-20T10:00:00Z');
        $this->assertEquals(new QueueView('core_async', 2, $waitingSince, 0, 0, []), self::view($views, 'core_async'));
        $this->assertCount(1, self::view($views, 'core_chat')->running);
        $this->assertEquals(new QueueView('anime_episode_download', 1, $waitingSince, 0, 0, []), self::view($views, 'anime_episode_download'));
    }

    public function testTheQueuesFollowTheOrderOfTheWorkers(): void
    {
        $views = $this->createReader()->getViews([
            new WorkerView('website-messenger-anime', ['anime_episode_download'], 6, []),
            new WorkerView('website-messenger-core', ['core_async'], 1, []),
            new WorkerView('website-scheduler-all', ['scheduler_default'], 1, []),
        ], []);

        $this->assertSame(['anime_episode_download', 'core_async', 'core_chat'], array_column($views, 'name'));
    }
}
