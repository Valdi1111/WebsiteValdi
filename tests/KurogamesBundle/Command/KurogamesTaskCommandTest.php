<?php

namespace App\Tests\KurogamesBundle\Command;

use App\GamesBundle\Service\ReminderGate;
use App\KurogamesBundle\Command\KurogamesTaskCommand;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Message\Batch\CodeRedeemBatchMessage;
use App\KurogamesBundle\Message\Batch\DailiesReminderBatchMessage;
use App\KurogamesBundle\Message\Batch\TokenRefreshBatchMessage;
use App\KurogamesBundle\Message\Batch\WeekliesReminderBatchMessage;
use App\KurogamesBundle\Message\Profile\DailiesReminderProfileMessage;
use App\KurogamesBundle\Message\Profile\StaminaCheckProfileMessage;
use App\KurogamesBundle\Message\Profile\WeekliesReminderProfileMessage;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use App\KurogamesBundle\Service\WutheringWavesService;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\SentStamp;

/**
 * kurogames:task with the real schedule parameters and a recording bus: messages are only queued on the double,
 * never handled (the shared flow is in AbstractTaskCommandTest).
 */
class KurogamesTaskCommandTest extends KernelTestCase
{
    /** @var list<Envelope> */
    private array $dispatched = [];

    private function createTester(): CommandTester
    {
        self::bootKernel();
        $container = static::getContainer();

        $profile = (new KurogamesGameProfile())->setGameId(WutheringWavesService::GAME_ID)->setGameBiz(WutheringWavesService::GAME_BIZ)->setGameName('Wuthering Waves')->setGameUid('600000001')->setRegion('Europe')->setNickname('Rover');
        (new \ReflectionProperty(KurogamesGameProfile::class, 'id'))->setValue($profile, 7);
        $repository = $this->createStub(KurogamesGameProfileRepository::class);
        $repository->method('find')->willReturnCallback(static fn (int $id): ?KurogamesGameProfile => 7 === $id ? $profile : null);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message, array $stamps = []): Envelope {
            $envelope = Envelope::wrap($message, $stamps);
            $this->dispatched[] = $envelope;

            return $envelope->with(new SentStamp('App\\Transport\\TestSender', 'kurogames'));
        });

        $command = new KurogamesTaskCommand(
            $repository,
            $bus,
            $container->getParameter('kurogames.tasks'),
            $container->getParameter('kurogames.timezones'),
        );
        $command->setReminderGate(new ReminderGate(new ArrayAdapter()));

        return new CommandTester($command);
    }

    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function profileTasks(): iterable
    {
        yield 'stamina' => ['stamina', StaminaCheckProfileMessage::class];
        yield 'dailies' => ['dailies_reminder', DailiesReminderProfileMessage::class];
        yield 'weeklies' => ['weeklies_reminder', WeekliesReminderProfileMessage::class];
    }

    #[DataProvider('profileTasks')]
    public function testTaskForAProfileQueuesItsProfileMessage(string $task, string $messageClass): void
    {
        $tester = $this->createTester();

        self::assertSame(Command::SUCCESS, $tester->execute(['task' => $task, '--profile-id' => ['7']]), $tester->getDisplay());
        self::assertCount(1, $this->dispatched);
        $message = $this->dispatched[0]->getMessage();
        self::assertInstanceOf($messageClass, $message);
        self::assertSame(7, $message->getGameProfileId());
    }

    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function regionalTasks(): iterable
    {
        yield 'dailies' => ['dailies_reminder', DailiesReminderBatchMessage::class];
        yield 'weeklies' => ['weeklies_reminder', WeekliesReminderBatchMessage::class];
    }

    #[DataProvider('regionalTasks')]
    public function testRegionalReminderQueuesOneBatchPerServerRegion(string $task, string $messageClass): void
    {
        $tester = $this->createTester();

        self::assertSame(Command::SUCCESS, $tester->execute(['task' => $task]), $tester->getDisplay());
        $regions = array_map(static function (Envelope $envelope) use ($messageClass): string {
            $message = $envelope->getMessage();
            self::assertInstanceOf($messageClass, $message);

            return $message->getTimezone();
        }, $this->dispatched);
        self::assertSame(['America', 'Europe', 'Asia', 'HMT', 'SEA'], $regions);
    }

    public function testBatchOnlyTasks(): void
    {
        $tester = $this->createTester();

        self::assertSame(Command::SUCCESS, $tester->execute(['task' => 'token_refresh']), $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->execute(['task' => 'code_redeem']), $tester->getDisplay());
        self::assertSame([TokenRefreshBatchMessage::class, CodeRedeemBatchMessage::class], array_map(static fn (Envelope $envelope): string => $envelope->getMessage()::class, $this->dispatched));

        // The token refresh works per account, and a code is notified once to every profile: they cannot run for a profile
        $this->dispatched = [];
        foreach (['token_refresh', 'code_redeem'] as $task) {
            self::assertSame(Command::FAILURE, $tester->execute(['task' => $task, '--profile-id' => ['7']]), $task);
            self::assertStringContainsString('only runs for every eligible profile', $tester->getDisplay());
        }
        self::assertSame([], $this->dispatched);
    }
}
