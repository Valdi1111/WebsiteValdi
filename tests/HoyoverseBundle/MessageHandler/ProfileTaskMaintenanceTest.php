<?php

namespace App\Tests\HoyoverseBundle\MessageHandler;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Presenter\StaminaPresenter;
use App\GamesBundle\Service\DurationFormatter;
use App\GamesBundle\Service\ReminderGate;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseDiaryMonth;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Exception\RetrieveDiaryDataException;
use App\HoyoverseBundle\Exception\RetrieveNotesDataException;
use App\HoyoverseBundle\Exception\SignInFailedException;
use App\HoyoverseBundle\Message\Profile\HoyolabCheckInProfileMessage;
use App\HoyoverseBundle\Message\Profile\HoyolabMissedCheckInProfileMessage;
use App\HoyoverseBundle\Message\Profile\StaminaCheckProfileMessage;
use App\HoyoverseBundle\Message\Profile\SyncDiaryPageProfileMessage;
use App\HoyoverseBundle\MessageHandler\Profile\HoyolabCheckInProfileHandler;
use App\HoyoverseBundle\MessageHandler\Profile\HoyolabMissedCheckInProfileHandler;
use App\HoyoverseBundle\MessageHandler\Profile\StaminaCheckProfileHandler;
use App\HoyoverseBundle\MessageHandler\Profile\SyncDiaryPageProfileHandler;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use App\HoyoverseBundle\Repository\HoyoverseDiaryMonthRepository;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\Diary\DiaryMonthSync;
use App\HoyoverseBundle\Service\HonkaiStarRailService;
use App\Tests\HoyoverseBundle\CookieUtilsStubTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * HoYoLAB answers 10307 while a game is in maintenance: the periodic tasks end quietly (no retry, no failed message,
 * no notification), the check-ins and the paginated syncs keep the Messenger retries and the failed transport.
 */
class ProfileTaskMaintenanceTest extends TestCase
{
    use CookieUtilsStubTrait;

    private static function profile(): HoyoverseGameProfile
    {
        $account = (new HoyoverseAccount())->setUser(new User())->setCookie('ltoken_v2=test; ltuid_v2=123;');

        return (new HoyoverseGameProfile())
            ->setAccount($account)
            ->setGameId(HonkaiStarRailService::GAME_ID)
            ->setGameBiz('hkrpg_global')
            ->setGameUid('100000001')
            ->setGameName('Honkai: Star Rail')
            ->setNickname('Trailblazer')
            ->setLevel(70)
            ->setStaminaCheck(true)
            ->setNotificationPlatforms(['telegram']);
    }

    private function locator(object $gameService): ServiceCollectionInterface
    {
        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($gameService);

        return $locator;
    }

    private function repository(): HoyoverseGameProfileRepository
    {
        $repository = $this->createStub(HoyoverseGameProfileRepository::class);
        $repository->method('find')->willReturn(self::profile());

        return $repository;
    }

    private function runStaminaCheck(int $retcode): void
    {
        $hsr = $this->createStub(HonkaiStarRailService::class);
        $hsr->method('getStaminaData')->willThrowException(
            new RetrieveNotesDataException("API returned error retcode [{$retcode}]: ")->setHoyolabRetcode($retcode)
        );

        $notificationService = $this->createMock(UnifiedNotificationService::class);
        $notificationService->expects($this->never())->method('sendToUser');

        $handler = new StaminaCheckProfileHandler($this->repository(), $this->parsingCookieUtils(), $this->locator($hsr), new NullLogger(), $notificationService);
        $handler->setStaminaPresenter(new StaminaPresenter(new GameProfileEmbedFactory(new MockClock()), new DurationFormatter()));
        $handler->setReminderGate(new ReminderGate(new ArrayAdapter()));
        $handler(new StaminaCheckProfileMessage(1));
    }

    public function testPeriodicTaskEndsQuietlyDuringMaintenance(): void
    {
        // Returning normally is what keeps Messenger from retrying and from sending the message to the failed transport
        $this->runStaminaCheck(10307);

        $this->addToAssertionCount(1);
    }

    public function testOtherErrorsStillReachMessenger(): void
    {
        $this->expectException(RetrieveNotesDataException::class);

        $this->runStaminaCheck(-1);
    }

    public static function checkInHandlers(): iterable
    {
        yield 'daily check-in' => [HoyolabCheckInProfileHandler::class, new HoyolabCheckInProfileMessage(1)];
        yield 'missed check-in' => [HoyolabMissedCheckInProfileHandler::class, new HoyolabMissedCheckInProfileMessage(1)];
    }

    /**
     * @param class-string<HoyolabCheckInProfileHandler|HoyolabMissedCheckInProfileHandler> $handlerClass
     */
    #[DataProvider('checkInHandlers')]
    public function testCheckInKeepsTheFailedMessageDuringMaintenance(string $handlerClass, object $message): void
    {
        $hsr = $this->createStub(HonkaiStarRailService::class);
        $hsr->method('checkIn')->willThrowException(
            new SignInFailedException('API returned error retcode [10307]: ')->setHoyolabRetcode(10307)
        );

        $handler = new $handlerClass(
            $this->repository(),
            $this->parsingCookieUtils(),
            $this->locator($hsr),
            new NullLogger(),
            $this->createStub(UnifiedNotificationService::class),
        );
        $handler->setEmbedFactory(new GameProfileEmbedFactory(new MockClock()));

        $this->expectException(SignInFailedException::class);

        $handler($message);
    }

    public function testDiarySyncKeepsTheFailedMessageDuringMaintenance(): void
    {
        $hsr = $this->createStub(HonkaiStarRailService::class);
        $hsr->method('getDiaryEntries')->willThrowException(
            new RetrieveDiaryDataException('API returned error retcode [10307]: ')->setHoyolabRetcode(10307)
        );

        $handler = new SyncDiaryPageProfileHandler(
            $this->repository(),
            $this->parsingCookieUtils(),
            $this->locator($hsr),
            new NullLogger(),
            $this->createStub(UnifiedNotificationService::class),
        );
        $monthRepository = $this->createStub(HoyoverseDiaryMonthRepository::class);
        $monthRepository->method('findMonth')->willReturn(new HoyoverseDiaryMonth(self::profile(), GameDiaryCurrency::STELLAR_JADE, '2026-11'));
        $handler->setMonthRepository($monthRepository);
        $handler->setMonthSync($this->createStub(DiaryMonthSync::class));
        $handler->setBus($this->createStub(MessageBusInterface::class));

        $this->expectException(RetrieveDiaryDataException::class);

        $handler(new SyncDiaryPageProfileMessage(1, GameDiaryCurrency::STELLAR_JADE, '202611', '2026-11', 1));
    }
}
