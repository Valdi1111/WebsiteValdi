<?php

namespace App\Tests\GryphlineBundle\MessageHandler;

use App\GryphlineBundle\Message\Batch\DailiesReminderBatchMessage;
use App\GryphlineBundle\Message\Batch\WebCheckInBatchMessage;
use App\GryphlineBundle\Message\Batch\WebMissedCheckInBatchMessage;
use App\GryphlineBundle\Message\Profile\WebMissedCheckInProfileMessage;
use App\GryphlineBundle\MessageHandler\Batch\WebMissedCheckInBatchHandler;
use App\GryphlineBundle\Message\Batch\StaminaCheckBatchMessage;
use App\GryphlineBundle\Message\Batch\WeekliesReminderBatchMessage;
use App\GryphlineBundle\Message\Profile\DailiesReminderProfileMessage;
use App\GryphlineBundle\Message\Profile\WebCheckInProfileMessage;
use App\GryphlineBundle\Message\Profile\StaminaCheckProfileMessage;
use App\GryphlineBundle\Message\Profile\WeekliesReminderProfileMessage;
use App\GryphlineBundle\MessageHandler\Batch\DailiesReminderBatchHandler;
use App\GryphlineBundle\MessageHandler\Batch\WebCheckInBatchHandler;
use App\GryphlineBundle\MessageHandler\Batch\StaminaCheckBatchHandler;
use App\GryphlineBundle\MessageHandler\Batch\WeekliesReminderBatchHandler;
use App\GryphlineBundle\Repository\GryphlineGameProfileRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

class GryphlineBatchHandlerTest extends TestCase
{
    public function testWebCheckInBatchHandlerDispatchesProfileMessages(): void
    {
        $repo = $this->createMock(GryphlineGameProfileRepository::class);
        $repo->expects($this->once())
            ->method('findEligibleProfileIds')
            ->with('webCheckIn', null)
            ->willReturn([
                ['id' => 10, 'gameBiz' => 'endfield'],
                ['id' => 20, 'gameBiz' => 'endfield'],
            ]);

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $delays = [];
        $bus->expects($this->exactly(2))
            ->method('dispatch')
            ->willReturnCallback(function ($msg, array $stamps) use (&$dispatched, &$delays) {
                $dispatched[] = $msg;
                $envelope = new Envelope($msg, $stamps);
                $delays[] = $envelope->last(DelayStamp::class)?->getDelay();

                return $envelope;
            });

        $handler = new WebCheckInBatchHandler($repo, $bus, new NullLogger());
        $handler(new WebCheckInBatchMessage());

        $this->assertCount(2, $dispatched);
        $this->assertInstanceOf(WebCheckInProfileMessage::class, $dispatched[0]);
        $this->assertSame(10, $dispatched[0]->getGameProfileId());
        $this->assertSame(20, $dispatched[1]->getGameProfileId());
        $this->assertSame([null, 5000], $delays, 'The players of a game start a few seconds apart');
    }

    public function testStaminaCheckBatchHandlerDispatchesProfileMessages(): void
    {
        $repo = $this->createMock(GryphlineGameProfileRepository::class);
        $repo->expects($this->once())
            ->method('findEligibleProfileIds')
            ->with('staminaCheck', null)
            ->willReturn([
                ['id' => 15, 'gameBiz' => 'endfield'],
            ]);

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function ($msg) use (&$dispatched) {
                $dispatched[] = $msg;
                return new Envelope($msg);
            });

        $handler = new StaminaCheckBatchHandler($repo, $bus, new NullLogger());
        $handler(new StaminaCheckBatchMessage());

        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(StaminaCheckProfileMessage::class, $dispatched[0]);
        $this->assertSame(15, $dispatched[0]->getGameProfileId());
    }

    public function testDailiesReminderBatchHandlerDispatchesRegionalProfileMessages(): void
    {
        $repo = $this->createMock(GryphlineGameProfileRepository::class);
        $repo->expects($this->once())
            ->method('findEligibleProfileIds')
            ->with('dailiesCheck', null, 'America/New_York')
            ->willReturn([
                ['id' => 30, 'gameBiz' => 'endfield'],
            ]);

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function ($msg) use (&$dispatched) {
                $dispatched[] = $msg;
                return new Envelope($msg);
            });

        $handler = new DailiesReminderBatchHandler($repo, $bus, new NullLogger());
        $handler(new DailiesReminderBatchMessage('America/New_York'));

        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(DailiesReminderProfileMessage::class, $dispatched[0]);
        $this->assertSame(30, $dispatched[0]->getGameProfileId());
    }

    public function testWeekliesReminderBatchHandlerDispatchesRegionalProfileMessages(): void
    {
        $repo = $this->createMock(GryphlineGameProfileRepository::class);
        $repo->expects($this->once())
            ->method('findEligibleProfileIds')
            ->with('weekliesCheck', null, 'Europe/Rome')
            ->willReturn([
                ['id' => 40, 'gameBiz' => 'endfield'],
            ]);

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function ($msg) use (&$dispatched) {
                $dispatched[] = $msg;
                return new Envelope($msg);
            });

        $handler = new WeekliesReminderBatchHandler($repo, $bus, new NullLogger());
        $handler(new WeekliesReminderBatchMessage('Europe/Rome'));

        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(WeekliesReminderProfileMessage::class, $dispatched[0]);
        $this->assertSame(40, $dispatched[0]->getGameProfileId());
    }

    public function testWebMissedCheckInBatchHandlerDispatchesProfileMessages(): void
    {
        $repo = $this->createMock(GryphlineGameProfileRepository::class);
        $repo->expects($this->once())
            ->method("findEligibleProfileIds")
            ->with("webMissedCheckIn", null)
            ->willReturn([
                ["id" => 50, "gameBiz" => "endfield"],
            ]);

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())
            ->method("dispatch")
            ->willReturnCallback(function ($msg) use (&$dispatched) {
                $dispatched[] = $msg;
                return new Envelope($msg);
            });

        $handler = new WebMissedCheckInBatchHandler($repo, $bus, new NullLogger());
        $handler(new WebMissedCheckInBatchMessage());

        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(WebMissedCheckInProfileMessage::class, $dispatched[0]);
        $this->assertSame(50, $dispatched[0]->getGameProfileId());
    }
}
