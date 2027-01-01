<?php

namespace App\Tests\PerfectworldBundle\Command;

use App\PerfectworldBundle\Command\PerfectworldTaskCommand;
use App\PerfectworldBundle\Message\Batch\CodeRedeemBatchMessage;
use App\PerfectworldBundle\Message\Batch\NteCatalogUpdateMessage;
use App\PerfectworldBundle\Repository\PerfectworldGameProfileRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\SentStamp;

/**
 * perfectworld:task: no task runs for given profiles (the shared flow is in AbstractTaskCommandTest).
 */
class PerfectworldTaskCommandTest extends TestCase
{
    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function tasks(): iterable
    {
        yield 'catalog' => ['catalog_update', NteCatalogUpdateMessage::class];
        yield 'codes' => ['code_redeem', CodeRedeemBatchMessage::class];
    }

    /**
     * @param class-string $messageClass
     */
    #[DataProvider('tasks')]
    public function testTaskQueuesTheScheduleMessageAndRefusesProfiles(string $task, string $messageClass): void
    {
        $dispatched = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message, array $stamps = []) use (&$dispatched): Envelope {
            $dispatched[] = $message;

            return Envelope::wrap($message, $stamps)->with(new SentStamp('App\\Transport\\TestSender', 'perfectworld'));
        });

        $tester = new CommandTester(new PerfectworldTaskCommand(
            $this->createStub(PerfectworldGameProfileRepository::class),
            $bus,
            [$task => ['enabled' => true, 'message_class' => $messageClass, 'cron' => '0 6 * * *', 'regional' => false]],
            [],
        ));

        self::assertSame(Command::SUCCESS, $tester->execute(['task' => $task]));
        self::assertCount(1, $dispatched);
        self::assertInstanceOf($messageClass, $dispatched[0]);
        self::assertStringContainsString('queued on perfectworld', $tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->execute(['task' => $task, '--profile-id' => ['1']]));
        self::assertCount(1, $dispatched);
    }
}
