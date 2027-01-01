<?php

namespace App\Tests\ElementagamesBundle\Command;

use App\ElementagamesBundle\Command\ElementagamesTaskCommand;
use App\ElementagamesBundle\Message\Batch\SessionKeepAliveMessage;
use App\ElementagamesBundle\Message\Batch\SpCatalogUpdateMessage;
use App\ElementagamesBundle\Repository\ElementagamesGameProfileRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\SentStamp;

/**
 * elementagames:task with the real schedule parameters and a recording bus (the shared flow is in
 * AbstractTaskCommandTest).
 */
class ElementagamesTaskCommandTest extends KernelTestCase
{
    /** @var list<object> */
    private array $dispatched = [];

    private function createTester(): CommandTester
    {
        self::bootKernel();
        $container = static::getContainer();

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message, array $stamps = []): Envelope {
            $this->dispatched[] = $message;

            return Envelope::wrap($message, $stamps)->with(new SentStamp('App\\Transport\\TestSender', 'elementagames'));
        });

        return new CommandTester(new ElementagamesTaskCommand(
            $this->createStub(ElementagamesGameProfileRepository::class),
            $bus,
            $container->getParameter('elementagames.tasks'),
            $container->getParameter('elementagames.timezones'),
        ));
    }

    public function testTheKeepAliveRunsWeekly(): void
    {
        self::bootKernel();
        $tasks = static::getContainer()->getParameter('elementagames.tasks');

        self::assertIsArray($tasks);
        self::assertSame(['session_keep_alive', 'catalog_update', 'pulls_reminder', 'timeline_update'], array_keys($tasks));
        self::assertSame(SessionKeepAliveMessage::class, $tasks['session_keep_alive']['message_class']);
        self::assertTrue($tasks['session_keep_alive']['enabled']);
        self::assertFalse($tasks['session_keep_alive']['regional']);
        self::assertSame('30 4 * * 3', $tasks['session_keep_alive']['cron'], 'Once a week: every call adds a login history row');
    }

    public function testTheCatalogIsRebuiltDaily(): void
    {
        $tester = $this->createTester();
        $task = static::getContainer()->getParameter('elementagames.tasks')['catalog_update'];

        self::assertEquals(
            ['cron' => '0 6 * * *', 'enabled' => true, 'message_class' => SpCatalogUpdateMessage::class, 'regional' => false],
            array_intersect_key($task, ['enabled' => true, 'message_class' => true, 'cron' => true, 'regional' => true]),
        );
        self::assertSame(Command::SUCCESS, $tester->execute(['task' => 'catalog_update']));
        self::assertInstanceOf(SpCatalogUpdateMessage::class, $this->dispatched[0]);
    }

    public function testKeepAliveQueuesTheBatchMessageOnItsTransport(): void
    {
        $tester = $this->createTester();

        self::assertSame(Command::SUCCESS, $tester->execute(['task' => 'session_keep_alive']));
        self::assertCount(1, $this->dispatched);
        self::assertInstanceOf(SessionKeepAliveMessage::class, $this->dispatched[0]);
        self::assertStringContainsString('queued on elementagames', $tester->getDisplay());
    }

    public function testKeepAliveDoesNotRunPerProfile(): void
    {
        $tester = $this->createTester();

        self::assertSame(Command::FAILURE, $tester->execute(['task' => 'session_keep_alive', '--profile-id' => ['1']]));
        self::assertSame([], $this->dispatched);
        self::assertStringContainsString('only runs for every eligible profile', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }
}
