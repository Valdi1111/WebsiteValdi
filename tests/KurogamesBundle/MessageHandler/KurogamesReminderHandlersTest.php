<?php

namespace App\Tests\KurogamesBundle\MessageHandler;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\EmbedField;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\GamesBundle\Presenter\DailiesPresenter;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Presenter\StaminaPresenter;
use App\GamesBundle\Presenter\WeekliesPresenter;
use App\GamesBundle\Service\DurationFormatter;
use App\GamesBundle\Service\ReminderGate;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Exception\KurogamesAuthException;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Message\Batch\DailiesReminderBatchMessage;
use App\KurogamesBundle\Message\Batch\StaminaCheckBatchMessage;
use App\KurogamesBundle\Message\Batch\WeekliesReminderBatchMessage;
use App\KurogamesBundle\Message\Profile\DailiesReminderProfileMessage;
use App\KurogamesBundle\Message\Profile\StaminaCheckProfileMessage;
use App\KurogamesBundle\Message\Profile\WeekliesReminderProfileMessage;
use App\KurogamesBundle\MessageHandler\Batch\DailiesReminderBatchHandler;
use App\KurogamesBundle\MessageHandler\Batch\StaminaCheckBatchHandler;
use App\KurogamesBundle\MessageHandler\Batch\WeekliesReminderBatchHandler;
use App\KurogamesBundle\MessageHandler\Profile\AbstractProfileTaskMessageHandler;
use App\KurogamesBundle\MessageHandler\Profile\DailiesReminderProfileHandler;
use App\KurogamesBundle\MessageHandler\Profile\StaminaCheckProfileHandler;
use App\KurogamesBundle\MessageHandler\Profile\WeekliesReminderProfileHandler;
use App\KurogamesBundle\Model\Game\GameInterface;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use App\KurogamesBundle\Service\KurogamesSessionService;
use App\KurogamesBundle\Service\Sdk\KurogamesSdkClient;
use App\KurogamesBundle\Service\WutheringWavesService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Stamina, dailies and weeklies reminders: the batch handlers pick the eligible profiles (per region for the
 * regional tasks), the profile handlers read the role data through the real game service, around a stubbed SDK
 * client and session service. The notifier is a double that records the embeds: nothing is ever sent.
 */
class KurogamesReminderHandlersTest extends TestCase
{
    /** @var list<array{User, UniversalEmbed, list<string>}> */
    private array $sent = [];

    private MockClock $clock;

    private User $user;

    private ReminderGate $reminderGate;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-28 17:14:00', 'UTC');
        $this->user = new User();
        $this->reminderGate = new ReminderGate(new ArrayAdapter());
    }

    private function profile(int $threshold = -1): KurogamesGameProfile
    {
        $profile = (new KurogamesGameProfile())
            ->setAccount((new KurogamesAccount())->setUser($this->user))
            ->setGameBiz(WutheringWavesService::GAME_BIZ)
            ->setGameName('Wuthering Waves')
            ->setGameUid('600000001')
            ->setRegion('Europe')
            ->updateParsedRegion()
            ->setNickname('Rover')
            ->setLevel(60)
            ->setStaminaThreshold($threshold)
            ->setNotificationPlatforms(['telegram']);
        (new \ReflectionProperty(KurogamesGameProfile::class, 'id'))->setValue($profile, 9);

        return $profile;
    }

    /**
     * @param array<string, mixed>|\Throwable $base "Base" block the SDK answers with, or the error it throws
     */
    private function game(array|\Throwable $base): WutheringWavesService
    {
        $session = $this->createStub(KurogamesSessionService::class);
        $session->method('getOauthCode')->willReturn('OAUTH');
        $sdk = $this->createStub(KurogamesSdkClient::class);
        $sdk->method('queryRole')->willReturnCallback(static fn (): array => $base instanceof \Throwable ? throw $base : ['Base' => $base]);

        $game = new WutheringWavesService(new NullLogger());
        $game->setNotesClock($this->clock);
        $game->setNotesApi($session, $sdk);

        return $game;
    }

    /**
     * @template T of AbstractProfileTaskMessageHandler
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function handler(string $class, ?KurogamesGameProfile $profile, ?GameInterface $game): AbstractProfileTaskMessageHandler
    {
        $repository = $this->createStub(KurogamesGameProfileRepository::class);
        $repository->method('find')->willReturn($profile);

        $notifier = $this->createStub(UnifiedNotificationService::class);
        $notifier->method('sendToUser')->willReturnCallback(function (User $user, UniversalEmbed $embed, array $platforms): void {
            $this->sent[] = [$user, $embed, $platforms];
        });

        $games = null !== $game ? [WutheringWavesService::GAME_BIZ => static fn (): GameInterface => $game] : [];
        $handler = new $class($repository, new ServiceLocator($games), new NullLogger(), $notifier);

        $embedFactory = new GameProfileEmbedFactory($this->clock);
        match ($class) {
            StaminaCheckProfileHandler::class => $handler->setStaminaPresenter(new StaminaPresenter($embedFactory, new DurationFormatter())),
            DailiesReminderProfileHandler::class => $handler->setDailiesPresenter(new DailiesPresenter($embedFactory)),
            WeekliesReminderProfileHandler::class => $handler->setWeekliesPresenter(new WeekliesPresenter($embedFactory)),
        };
        if ($handler instanceof StaminaCheckProfileHandler) {
            $handler->setReminderGate($this->reminderGate);
        }

        return $handler;
    }

    /**
     * @return array<string, string> field name => value
     */
    private static function fields(UniversalEmbed $embed): array
    {
        $fields = [];
        /** @var EmbedField $field */
        foreach ($embed->getFields() as $field) {
            $fields[$field->getName()] = $field->getValue();
        }

        return $fields;
    }

    // ------------------------------------------------------------------ batch

    public function testStaminaBatchDispatchesOneMessagePerEligibleProfile(): void
    {
        $repository = $this->createMock(KurogamesGameProfileRepository::class);
        $repository->expects($this->once())->method('findEligibleProfileIds')->with('staminaCheck', null, null)
            ->willReturn([['id' => 10, 'gameBiz' => 'wuwa'], ['id' => 20, 'gameBiz' => 'wuwa']]);

        $dispatched = [];
        $delays = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message, array $stamps) use (&$dispatched, &$delays): Envelope {
            $dispatched[] = $message;
            $envelope = new Envelope($message, $stamps);
            $delays[] = $envelope->last(DelayStamp::class)?->getDelay();

            return $envelope;
        });

        (new StaminaCheckBatchHandler($repository, $bus, new NullLogger()))(new StaminaCheckBatchMessage());

        $this->assertCount(2, $dispatched);
        $this->assertInstanceOf(StaminaCheckProfileMessage::class, $dispatched[0]);
        $this->assertSame([10, 20], array_map(static fn (StaminaCheckProfileMessage $message): int => $message->getGameProfileId(), $dispatched));
        $this->assertSame([null, 5000], $delays, 'The players of a game start a few seconds apart');
    }

    /**
     * @return iterable<string, array{class-string, object, string, class-string}>
     */
    public static function regionalBatches(): iterable
    {
        yield 'dailies' => [DailiesReminderBatchHandler::class, new DailiesReminderBatchMessage('Europe'), 'dailiesCheck', DailiesReminderProfileMessage::class];
        yield 'weeklies' => [WeekliesReminderBatchHandler::class, new WeekliesReminderBatchMessage('Asia'), 'weekliesCheck', WeekliesReminderProfileMessage::class];
    }

    #[DataProvider('regionalBatches')]
    public function testRegionalBatchOnlyPicksTheProfilesOfItsRegion(string $handlerClass, object $message, string $featureField, string $profileMessageClass): void
    {
        // The region key of the message is matched against the parsedTimezone column of the profiles
        $repository = $this->createMock(KurogamesGameProfileRepository::class);
        $repository->expects($this->once())->method('findEligibleProfileIds')->with($featureField, null, $message->getTimezone())
            ->willReturn([['id' => 15, 'gameBiz' => 'wuwa']]);

        $dispatched = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
            $dispatched[] = $message;

            return new Envelope($message);
        });

        (new $handlerClass($repository, $bus, new NullLogger()))($message);

        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf($profileMessageClass, $dispatched[0]);
        $this->assertSame(15, $dispatched[0]->getGameProfileId());
    }

    // ---------------------------------------------------------------- stamina

    public function testStaminaNotifiesWhenFull(): void
    {
        $handler = $this->handler(StaminaCheckProfileHandler::class, $this->profile(), $this->game(['Energy' => 240, 'MaxEnergy' => 240, 'EnergyRecoverTime' => 0]));
        $handler(new StaminaCheckProfileMessage(9));

        $this->assertCount(1, $this->sent);
        [$user, $embed, $platforms] = $this->sent[0];
        $this->assertSame($this->user, $user);
        $this->assertSame(['telegram'], $platforms);
        $this->assertSame('Wuthering Waves - Stamina Reminder', $embed->getTitle());
        $this->assertSame('Your Waveplates are full!', $embed->getDescription());
        $this->assertSame('240/240', self::fields($embed)['Stamina']);
    }

    public function testStaminaNotifiesFromTheThreshold(): void
    {
        $base = ['Energy' => 200, 'MaxEnergy' => 240, 'EnergyRecoverTime' => ($this->clock->now()->getTimestamp() + 40 * 360) * 1000];
        $handler = $this->handler(StaminaCheckProfileHandler::class, $this->profile(200), $this->game($base));
        $handler(new StaminaCheckProfileMessage(9));

        $this->assertCount(1, $this->sent);
        $embed = $this->sent[0][1];
        $this->assertSame('Your Waveplates are within the set threshold!', $embed->getDescription());
        $this->assertSame('200/240', self::fields($embed)['Stamina']);
        $this->assertArrayHasKey('Recovery Time', self::fields($embed));
    }

    public function testStaminaBelowTheThresholdOrNotFullIsNotNotified(): void
    {
        $base = ['Energy' => 199, 'MaxEnergy' => 240, 'EnergyRecoverTime' => 1795929163736];

        $this->handler(StaminaCheckProfileHandler::class, $this->profile(200), $this->game($base))(new StaminaCheckProfileMessage(9));
        // Threshold off: only when full
        $this->handler(StaminaCheckProfileHandler::class, $this->profile(-1), $this->game($base))(new StaminaCheckProfileMessage(9));
        // Unknown count
        $this->handler(StaminaCheckProfileHandler::class, $this->profile(0), $this->game(['MaxEnergy' => 240]))(new StaminaCheckProfileMessage(9));

        $this->assertSame([], $this->sent);
    }

    // ---------------------------------------------------------------- dailies

    public function testDailiesNotifiesWhenTheDailyActivityIsNotComplete(): void
    {
        $handler = $this->handler(DailiesReminderProfileHandler::class, $this->profile(), $this->game(['Liveness' => 60, 'LivenessMaxCount' => 100]));
        $handler(new DailiesReminderProfileMessage(9));

        $this->assertCount(1, $this->sent);
        $embed = $this->sent[0][1];
        $this->assertSame('Wuthering Waves - Dailies Reminder', $embed->getTitle());
        $this->assertStringContainsString('last save of the game server', (string) $embed->getDescription());
        $this->assertSame('60/100', self::fields($embed)['Daily Activity']);
    }

    public function testDailiesCompleteOrUnknownAreNotNotified(): void
    {
        $this->handler(DailiesReminderProfileHandler::class, $this->profile(), $this->game(['Liveness' => 100, 'LivenessMaxCount' => 100]))(new DailiesReminderProfileMessage(9));
        $this->handler(DailiesReminderProfileHandler::class, $this->profile(), $this->game(['Energy' => 1]))(new DailiesReminderProfileMessage(9));

        $this->assertSame([], $this->sent);
    }

    // --------------------------------------------------------------- weeklies

    public function testWeekliesNotifiesWhileChallengesAreLeft(): void
    {
        $handler = $this->handler(WeekliesReminderProfileHandler::class, $this->profile(), $this->game(['WeeklyInstCount' => 2]));
        $handler(new WeekliesReminderProfileMessage(9));

        $this->assertCount(1, $this->sent);
        $embed = $this->sent[0][1];
        $this->assertSame('Wuthering Waves - Weeklies Reminder', $embed->getTitle());
        // 2 left of 3 = 1 done
        $this->assertSame('1/3', self::fields($embed)['Weekly Challenges']);
    }

    public function testWeekliesWithNoChallengeLeftOrUnknownAreNotNotified(): void
    {
        $this->handler(WeekliesReminderProfileHandler::class, $this->profile(), $this->game(['WeeklyInstCount' => 0]))(new WeekliesReminderProfileMessage(9));
        $this->handler(WeekliesReminderProfileHandler::class, $this->profile(), $this->game(['Energy' => 1]))(new WeekliesReminderProfileMessage(9));

        $this->assertSame([], $this->sent);
    }

    // ----------------------------------------------------------------- errors

    public function testMissingProfileOrGameIsSkipped(): void
    {
        $this->handler(StaminaCheckProfileHandler::class, null, $this->game(['Energy' => 240, 'MaxEnergy' => 240]))(new StaminaCheckProfileMessage(404));
        $this->handler(StaminaCheckProfileHandler::class, $this->profile(), null)(new StaminaCheckProfileMessage(9));
        $this->handler(StaminaCheckProfileHandler::class, $this->profile()->setAccount(null), $this->game(['Energy' => 240, 'MaxEnergy' => 240]))(new StaminaCheckProfileMessage(9));

        $this->assertSame([], $this->sent);
    }

    public function testRefusedSessionEndsWithoutRetryNorNotification(): void
    {
        // Thrown again, Messenger would retry and send the dead auto token three more times
        $this->handler(StaminaCheckProfileHandler::class, $this->profile(), $this->game(new KurogamesAuthException()))(new StaminaCheckProfileMessage(9));

        $this->assertSame([], $this->sent);
    }

    public function testOutageIsThrownForTheMessengerRetry(): void
    {
        // The next run of a daily or weekly reminder is after the reset: the retry is its only second chance
        $handler = $this->handler(DailiesReminderProfileHandler::class, $this->profile(), $this->game(new KurogamesUnavailableException()));

        try {
            $handler(new DailiesReminderProfileMessage(9));
            $this->fail('An outage must reach Messenger.');
        } catch (KurogamesUnavailableException) {
        }
        $this->assertSame([], $this->sent);
    }

    public function testOtherErrorsAreThrownForTheMessengerRetry(): void
    {
        $handler = $this->handler(WeekliesReminderProfileHandler::class, $this->profile(), $this->game(new KurogamesException('Kuro Games returned no data for this game profile.')));

        $this->expectException(KurogamesException::class);
        $handler(new WeekliesReminderProfileMessage(9));
    }

    public function testStaminaIsNotifiedOnceUntilItIsSpent(): void
    {
        $sent = [];
        foreach ([200, 205, 240, 80, 200, 205] as $energy) {
            $this->handler(StaminaCheckProfileHandler::class, $this->profile(200), $this->game(['Energy' => $energy, 'MaxEnergy' => 240]))(new StaminaCheckProfileMessage(9));
            $sent[] = \count($this->sent);
        }

        $this->assertSame([1, 1, 1, 1, 2, 2], $sent);
    }
}
