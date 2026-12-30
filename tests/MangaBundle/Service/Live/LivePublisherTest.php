<?php

namespace App\Tests\MangaBundle\Service\Live;

use App\MangaBundle\Service\Live\LivePublisher;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * What the open pages are told of the covers, and a hub that fails.
 */
class LivePublisherTest extends TestCase
{
    public function testTheCoversAreForEveryReader(): void
    {
        $updates = [];
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(static function (Update $update) use (&$updates): string {
            $updates[] = $update;

            return 'urn:uuid:test';
        });

        new LivePublisher($hub, new NullLogger())->covers([5, 7]);

        $this->assertCount(1, $updates);
        $this->assertSame(['https://manga.valdi.ovh/changes'], $updates[0]->getTopics());
        $this->assertTrue($updates[0]->isPrivate());
        $this->assertSame(['type' => 'covers', 'series' => [5, 7]], json_decode($updates[0]->getData(), true));
    }

    public function testAHubThatFailsDoesNotStopTheWorker(): void
    {
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willThrowException(new \RuntimeException('Failed to send an update.'));
        $logger = new BufferingLogger();

        new LivePublisher($hub, $logger)->covers([1]);

        $this->assertSame(['warning'], array_column($logger->cleanLogs(), 0));
    }
}
