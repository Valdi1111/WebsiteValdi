<?php

namespace App\Tests\GryphlineBundle\MessageHandler;

use App\GamesBundle\Service\CheckIn\CheckInSummaries;
use App\GamesBundle\Model\CheckIn\CheckInSlot;
use App\GamesBundle\Model\CheckIn\CheckInOutcome;
use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\GameNotes\GameNotesDailies;
use App\GamesBundle\Model\GameNotes\GameNotesProgressMetric;
use App\GamesBundle\Model\GameNotes\GameNotesStamina;
use App\GamesBundle\Model\GameNotes\GameNotesWeeklies;
use App\GamesBundle\Presenter\DailiesPresenter;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Presenter\StaminaPresenter;
use App\GamesBundle\Presenter\WeekliesPresenter;
use App\GamesBundle\Service\DurationFormatter;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\GamesBundle\Service\Notification\GamesNotifier;
use App\GryphlineBundle\Entity\GryphlineAccount;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Exception\SkportApiException;
use App\GryphlineBundle\Exception\SkportAuthException;
use App\GryphlineBundle\Exception\SkportUnavailableException;
use App\GryphlineBundle\Message\Profile\DailiesReminderProfileMessage;
use App\GryphlineBundle\Message\Profile\SkportCheckInProfileMessage;
use App\GryphlineBundle\Message\Profile\SkportMissedCheckInProfileMessage;
use App\GryphlineBundle\MessageHandler\Profile\SkportMissedCheckInProfileHandler;
use App\GryphlineBundle\Message\Profile\StaminaCheckProfileMessage;
use App\GryphlineBundle\Message\Profile\WeekliesReminderProfileMessage;
use App\GryphlineBundle\MessageHandler\Profile\DailiesReminderProfileHandler;
use App\GryphlineBundle\MessageHandler\Profile\SkportCheckInProfileHandler;
use App\GryphlineBundle\MessageHandler\Profile\StaminaCheckProfileHandler;
use App\GryphlineBundle\MessageHandler\Profile\WeekliesReminderProfileHandler;
use App\GamesBundle\Model\Game\AwardData;
use App\GamesBundle\Model\Game\CheckInResult;
use App\GamesBundle\Service\ReminderGate;
use App\GryphlineBundle\Model\Game\GameInterface;
use App\GryphlineBundle\Repository\GryphlineGameProfileRepository;
use App\GryphlineBundle\Service\ArknightsEndfieldService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\Service\ServiceCollectionInterface;

class GryphlineProfileHandlerTest extends TestCase
{
    private static function embedFactory(): GameProfileEmbedFactory
    {
        return new GameProfileEmbedFactory(new MockClock());
    }

    private function createProfileWithUser(int $id = 1, string $biz = 'endfield'): GryphlineGameProfile
    {
        $user = new User();
        $account = new GryphlineAccount();
        $account->setUser($user);

        return (new GryphlineGameProfile())
            ->setAccount($account)
            ->setGameBiz($biz)
            ->setGameUid('123456789')
            ->setGameName('Arknights: Endfield')
            ->setNickname('Doctor')
            ->setLevel(60);
    }

    public function testStaminaCheckProfileHandlerNotifiesWhenAboveThreshold(): void
    {
        $profile = $this->createProfileWithUser();
        $profile->setStaminaCheck(true)->setStaminaThreshold(200);

        $repo = $this->createStub(GryphlineGameProfileRepository::class);
        $repo->method('find')->willReturn($profile);

        $staminaData = (new GameNotesStamina())
            ->setCurrentStamina(250)
            ->setMaxStamina(360)
            ->setStaminaRecoverTime(3600);

        $arknightsEndfieldService = $this->createStub(ArknightsEndfieldService::class);
        $arknightsEndfieldService->method('getStaminaData')->willReturn($staminaData);

        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($arknightsEndfieldService);

        $notificationService = $this->createMock(GamesNotifier::class);
        $notificationService->expects($this->once())
            ->method('sendToUser')
            ->with(
                $this->isInstanceOf(User::class),
                $this->callback(function (UniversalEmbed $embed) {
                    $this->assertStringContainsString('Stamina Reminder', $embed->getTitle());
                    return true;
                })
            );

        $handler = new StaminaCheckProfileHandler($repo, $locator, new NullLogger(), $notificationService);
        $handler->setStaminaPresenter(new StaminaPresenter(self::embedFactory(), new DurationFormatter()));
        $handler->setReminderGate(new ReminderGate(new ArrayAdapter()));
        $handler(new StaminaCheckProfileMessage(1));
    }

    public function testStaminaCheckProfileHandlerSkipsWhenBelowThreshold(): void
    {
        $profile = $this->createProfileWithUser();
        $profile->setStaminaCheck(true)->setStaminaThreshold(300);

        $repo = $this->createStub(GryphlineGameProfileRepository::class);
        $repo->method('find')->willReturn($profile);

        $staminaData = (new GameNotesStamina())
            ->setCurrentStamina(150)
            ->setMaxStamina(360);

        $arknightsEndfieldService = $this->createStub(ArknightsEndfieldService::class);
        $arknightsEndfieldService->method('getStaminaData')->willReturn($staminaData);

        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($arknightsEndfieldService);

        $notificationService = $this->createMock(GamesNotifier::class);
        $notificationService->expects($this->never())->method('sendToUser');

        $handler = new StaminaCheckProfileHandler($repo, $locator, new NullLogger(), $notificationService);
        $handler->setStaminaPresenter(new StaminaPresenter(self::embedFactory(), new DurationFormatter()));
        $handler->setReminderGate(new ReminderGate(new ArrayAdapter()));
        $handler(new StaminaCheckProfileMessage(1));
    }

    public function testStaminaCheckProfileHandlerEarlyReturnsWhenGameDoesNotImplementHasStamina(): void
    {
        $profile = $this->createProfileWithUser();
        $repo = $this->createStub(GryphlineGameProfileRepository::class);
        $repo->method('find')->willReturn($profile);

        $gameService = $this->createStub(GameInterface::class); // Not HasStaminaInterface

        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($gameService);

        $notificationService = $this->createMock(GamesNotifier::class);
        $notificationService->expects($this->never())->method('sendToUser');

        $handler = new StaminaCheckProfileHandler($repo, $locator, new NullLogger(), $notificationService);
        $handler->setStaminaPresenter(new StaminaPresenter(self::embedFactory(), new DurationFormatter()));
        $handler->setReminderGate(new ReminderGate(new ArrayAdapter()));
        $handler(new StaminaCheckProfileMessage(1));
    }

    public function testDailiesReminderProfileHandlerNotifiesWhenIncomplete(): void
    {
        $profile = $this->createProfileWithUser();
        $repo = $this->createStub(GryphlineGameProfileRepository::class);
        $repo->method('find')->willReturn($profile);

        $dailies = new GameNotesDailies();
        $dailies->addDaily(
            (new GameNotesProgressMetric())
                ->setName('Daily Activation')
                ->setCurrentValue(60)
                ->setMaxValue(100)
        );

        $arknightsEndfieldService = $this->createStub(ArknightsEndfieldService::class);
        $arknightsEndfieldService->method('getDailiesData')->willReturn($dailies);

        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($arknightsEndfieldService);

        $notificationService = $this->createMock(GamesNotifier::class);
        $notificationService->expects($this->once())
            ->method('sendToUser')
            ->with(
                $this->isInstanceOf(User::class),
                $this->callback(function (UniversalEmbed $embed) {
                    $this->assertStringContainsString('Dailies Reminder', $embed->getTitle());
                    return true;
                })
            );

        $handler = new DailiesReminderProfileHandler($repo, $locator, new NullLogger(), $notificationService);
        $handler->setDailiesPresenter(new DailiesPresenter(self::embedFactory()));
        $handler(new DailiesReminderProfileMessage(1));
    }

    public function testDailiesReminderProfileHandlerSkipsWhenAllDone(): void
    {
        $profile = $this->createProfileWithUser();
        $repo = $this->createStub(GryphlineGameProfileRepository::class);
        $repo->method('find')->willReturn($profile);

        $dailies = new GameNotesDailies();
        $dailies->addDaily(
            (new GameNotesProgressMetric())
                ->setName('Daily Activation')
                ->setCurrentValue(100)
                ->setMaxValue(100)
        );

        $arknightsEndfieldService = $this->createStub(ArknightsEndfieldService::class);
        $arknightsEndfieldService->method('getDailiesData')->willReturn($dailies);

        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($arknightsEndfieldService);

        $notificationService = $this->createMock(GamesNotifier::class);
        $notificationService->expects($this->never())->method('sendToUser');

        $handler = new DailiesReminderProfileHandler($repo, $locator, new NullLogger(), $notificationService);
        $handler->setDailiesPresenter(new DailiesPresenter(self::embedFactory()));
        $handler(new DailiesReminderProfileMessage(1));
    }

    public function testWeekliesReminderProfileHandlerNotifiesWhenIncomplete(): void
    {
        $profile = $this->createProfileWithUser();
        $repo = $this->createStub(GryphlineGameProfileRepository::class);
        $repo->method('find')->willReturn($profile);

        $weeklies = new GameNotesWeeklies();
        $weeklies->addWeekly(
            (new GameNotesProgressMetric())
                ->setName('Weekly Mission')
                ->setCurrentValue(7)
                ->setMaxValue(10)
        );

        $arknightsEndfieldService = $this->createStub(ArknightsEndfieldService::class);
        $arknightsEndfieldService->method('getWeekliesData')->willReturn($weeklies);

        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($arknightsEndfieldService);

        $notificationService = $this->createMock(GamesNotifier::class);
        $notificationService->expects($this->once())
            ->method('sendToUser')
            ->with(
                $this->isInstanceOf(User::class),
                $this->callback(function (UniversalEmbed $embed) {
                    $this->assertStringContainsString('Weeklies Reminder', $embed->getTitle());
                    return true;
                })
            );

        $handler = new WeekliesReminderProfileHandler($repo, $locator, new NullLogger(), $notificationService);
        $handler->setWeekliesPresenter(new WeekliesPresenter(self::embedFactory()));
        $handler(new WeekliesReminderProfileMessage(1));
    }

    public function testSkportCheckInProfileHandlerSendsNotification(): void
    {
        $profile = $this->createProfileWithUser();
        $repo = $this->createStub(GryphlineGameProfileRepository::class);
        $repo->method('find')->willReturn($profile);

        $award = new AwardData();
        $award->setName('Oroberyl x100')->setCount(100);

        $checkInResult = (new CheckInResult())
            ->setStatus("success")
            ->setResult('Check-in completed successfully!')
            ->setTotalSignDay(15)
            ->setAwardData($award);

        $arknightsEndfieldService = $this->createStub(ArknightsEndfieldService::class);
        $arknightsEndfieldService->method('checkIn')->willReturn($checkInResult);

        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($arknightsEndfieldService);

        $notificationService = $this->createMock(GamesNotifier::class);
        $notificationService->expects($this->once())
            ->method('sendToUser')
            ->with(
                $this->isInstanceOf(User::class),
                $this->callback(function (UniversalEmbed $embed) {
                    $this->assertStringContainsString('Daily Check-In', $embed->getTitle());
                    $this->assertStringContainsString('Check-in completed successfully!', $embed->getDescription());
                    return true;
                })
            );

        $handler = new SkportCheckInProfileHandler($repo, $locator, new NullLogger(), $notificationService);
        $handler->setEmbedFactory(self::embedFactory());
        $handler(new SkportCheckInProfileMessage(1));
    }

    /**
     * @return iterable<string, array{CheckInResult|\Throwable, CheckInOutcome}>
     */
    public static function checkInsOfASummary(): iterable
    {
        $result = new CheckInResult()->setTotalSignDay(15)->setAwardData(new AwardData()->setName('Oroberyl')->setCount(100));

        yield 'claimed' => [$result, CheckInOutcome::fromResult($result)];
        yield 'lost session' => [new SkportAuthException('Token refused'), CheckInOutcome::sessionLost()];
    }

    #[DataProvider('checkInsOfASummary')]
    public function testSkportCheckInHandlersLeaveTheNotificationToTheSummary(CheckInResult|\Throwable $answer, CheckInOutcome $expected): void
    {
        $profile = $this->createProfileWithUser();
        $profile->getAccount()->setTokenRefreshFailed(true);
        $repo = $this->createStub(GryphlineGameProfileRepository::class);
        $repo->method('find')->willReturn($profile);
        $game = $this->createStub(ArknightsEndfieldService::class);
        $answer instanceof \Throwable ? $game->method('checkIn')->willThrowException($answer) : $game->method('checkIn')->willReturn($answer);
        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($game);
        $notificationService = $this->createMock(GamesNotifier::class);
        $notificationService->expects($this->never())->method('sendToUser');
        $slot = new CheckInSlot('check_in', 5, 'gryphline:1');

        foreach ([[SkportCheckInProfileHandler::class, new SkportCheckInProfileMessage(1)], [SkportMissedCheckInProfileHandler::class, new SkportMissedCheckInProfileMessage(1)]] as [$class, $message]) {
            $outcomes = [];
            $summaries = $this->createStub(CheckInSummaries::class);
            $summaries->method('close')->willReturnCallback(static function (CheckInSlot $closed, CheckInOutcome $outcome) use (&$outcomes): bool {
                $outcomes[] = $outcome;

                return true;
            });
            $handler = new $class($repo, $locator, new NullLogger(), $notificationService);
            $handler->setEmbedFactory(self::embedFactory());
            $handler->setCheckInSummaries($summaries);
            $handler($message->withSlot($slot));

            // The handler offers the lost session after each check-in, and the summary keeps the first outcome
            $this->assertEquals($expected, $outcomes[0]);
        }
    }

    public function testSkportMissedCheckInProfileHandlerSendsNotificationWhenNotAlreadySignedIn(): void
    {
        $profile = $this->createProfileWithUser();
        $repo = $this->createStub(GryphlineGameProfileRepository::class);
        $repo->method("find")->willReturn($profile);

        $award = new AwardData();
        $award->setName("Oroberyl x100")->setCount(100);

        $checkInResult = (new CheckInResult())
            ->setStatus("success")
            ->setAlreadySignedIn(false)
            ->setResult("Missed check-in recovered successfully!")
            ->setTotalSignDay(16)
            ->setAwardData($award);

        $arknightsEndfieldService = $this->createStub(ArknightsEndfieldService::class);
        $arknightsEndfieldService->method("checkIn")->willReturn($checkInResult);

        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method("has")->willReturn(true);
        $locator->method("get")->willReturn($arknightsEndfieldService);

        $notificationService = $this->createMock(GamesNotifier::class);
        $notificationService->expects($this->once())
            ->method("sendToUser")
            ->with(
                $this->isInstanceOf(User::class),
                $this->callback(function (UniversalEmbed $embed) {
                    $this->assertStringContainsString("Daily Check-In", $embed->getTitle());
                    $this->assertStringContainsString("Missed check-in recovered successfully!", $embed->getDescription());
                    return true;
                })
            );

        $handler = new SkportMissedCheckInProfileHandler($repo, $locator, new NullLogger(), $notificationService);
        $handler->setEmbedFactory(self::embedFactory());
        $handler(new SkportMissedCheckInProfileMessage(1));
    }

    public function testSkportMissedCheckInProfileHandlerSkipsNotificationWhenAlreadySignedIn(): void
    {
        $profile = $this->createProfileWithUser();
        $repo = $this->createStub(GryphlineGameProfileRepository::class);
        $repo->method("find")->willReturn($profile);

        $checkInResult = (new CheckInResult())
            ->setStatus("success")
            ->setAlreadySignedIn(true)
            ->setResult("Already signed in today.");

        $arknightsEndfieldService = $this->createStub(ArknightsEndfieldService::class);
        $arknightsEndfieldService->method("checkIn")->willReturn($checkInResult);

        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method("has")->willReturn(true);
        $locator->method("get")->willReturn($arknightsEndfieldService);

        $notificationService = $this->createMock(GamesNotifier::class);
        $notificationService->expects($this->never())->method("sendToUser");

        $handler = new SkportMissedCheckInProfileHandler($repo, $locator, new NullLogger(), $notificationService);
        $handler->setEmbedFactory(self::embedFactory());
        $handler(new SkportMissedCheckInProfileMessage(1));
    }

    public function testStaminaIsNotifiedOnceUntilItIsSpent(): void
    {
        $repo = $this->createStub(GryphlineGameProfileRepository::class);
        $repo->method('find')->willReturn($this->createProfileWithUser()->setStaminaThreshold(300));

        $endfieldService = $this->createStub(ArknightsEndfieldService::class);
        $endfieldService->method('getStaminaData')->willReturnOnConsecutiveCalls(...array_map(
            static fn (int $current): GameNotesStamina => new GameNotesStamina()->setCurrentStamina($current)->setMaxStamina(360),
            [300, 304, 360, 100, 300, 304]
        ));
        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($endfieldService);

        $notificationService = $this->createMock(GamesNotifier::class);
        $notificationService->expects($this->exactly(2))->method('sendToUser');
        $notificationService->method('isReachable')->willReturn(true);

        $handler = new StaminaCheckProfileHandler($repo, $locator, new NullLogger(), $notificationService);
        $handler->setStaminaPresenter(new StaminaPresenter(self::embedFactory(), new DurationFormatter()));
        $handler->setReminderGate(new ReminderGate(new ArrayAdapter()));
        for ($i = 0; $i < 6; ++$i) {
            $handler(new StaminaCheckProfileMessage(1));
        }
    }

    /**
     * @return iterable<string, array{\Throwable, bool, bool}>
     */
    public static function sessionErrors(): iterable
    {
        yield 'token refused, account flagged' => [new SkportAuthException('OAuth Step 1 failed: invalid token'), true, true];
        yield 'an outage says nothing about the token' => [new SkportUnavailableException(), true, false];
        yield 'an authentication error of a healthy account' => [new SkportAuthException('Could not find Endfield UID in binding list.'), false, false];
        yield 'another error of a flagged account' => [new SkportApiException('Notes HTTP error: 500'), true, false];
    }

    #[DataProvider('sessionErrors')]
    public function testOnlyALostSessionEndsTheTaskWithoutARetry(\Throwable $error, bool $flagged, bool $endsQuietly): void
    {
        $profile = $this->createProfileWithUser();
        $profile->getAccount()->setTokenRefreshFailed($flagged);
        $repo = $this->createStub(GryphlineGameProfileRepository::class);
        $repo->method('find')->willReturn($profile);
        $game = $this->createStub(ArknightsEndfieldService::class);
        $game->method('getStaminaData')->willThrowException($error);
        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($game);
        $notificationService = $this->createMock(GamesNotifier::class);
        $notificationService->expects($this->never())->method('sendToUser');
        $handler = new StaminaCheckProfileHandler($repo, $locator, new NullLogger(), $notificationService);

        if (!$endsQuietly) {
            $this->expectExceptionObject($error);
        }

        $handler(new StaminaCheckProfileMessage(1));
    }
}
