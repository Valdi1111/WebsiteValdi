<?php

namespace App\Tests\HoyoverseBundle\MessageHandler;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseDiaryMonth;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Exception\HoyolabException;
use App\HoyoverseBundle\Exception\RetrieveDiaryDataException;
use App\HoyoverseBundle\Exception\RetrieveNotesDataException;
use App\HoyoverseBundle\Exception\RetrieveSignInfoException;
use App\HoyoverseBundle\Message\Profile\HoyolabCheckInProfileMessage;
use App\HoyoverseBundle\Message\Profile\StaminaCheckProfileMessage;
use App\HoyoverseBundle\Message\Profile\SyncDiaryPageProfileMessage;
use App\HoyoverseBundle\Message\Profile\SyncPullsPageProfileMessage;
use App\HoyoverseBundle\MessageHandler\Profile\AbstractProfileTaskMessageHandler;
use App\HoyoverseBundle\MessageHandler\Profile\HoyolabCheckInProfileHandler;
use App\HoyoverseBundle\MessageHandler\Profile\StaminaCheckProfileHandler;
use App\HoyoverseBundle\MessageHandler\Profile\SyncDiaryPageProfileHandler;
use App\HoyoverseBundle\MessageHandler\Profile\SyncPullsPageProfileHandler;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use App\HoyoverseBundle\Model\ParsedCookie;
use App\HoyoverseBundle\Repository\HoyoverseAccountRepository;
use App\HoyoverseBundle\Repository\HoyoverseDiaryMonthRepository;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\HoyolabCookieUtilsService;
use App\HoyoverseBundle\Service\HoyolabSessionMonitor;
use App\HoyoverseBundle\Service\Pull\PullOperationTracker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * HoYoLAB refuses the session of an account: the periodic checks end quietly, no task is tried again when only a new
 * login can help, and the owner is told once in that case.
 */
class RefusedSessionTest extends TestCase
{
    private const string NOW = '2026-12-31 20:00:00';

    /** @var list<UniversalEmbed> */
    private array $notifications = [];

    private bool $flagSavedByAnotherWorker = false;

    private HoyoverseAccount $account;

    private ?ParsedCookie $cookie;

    protected function setUp(): void
    {
        $this->account = new HoyoverseAccount()->setUser(new User())->setCookieRefreshFailed(false);
        new \ReflectionProperty(HoyoverseAccount::class, 'id')->setValue($this->account, 42);
        $this->cookie = new ParsedCookie();
    }

    private function renewable(string $lastRenewal): void
    {
        $this->cookie = new ParsedCookie()->setStokenV2('v2_st');
        $this->account->setLastCookieRefreshedAt(new \DateTimeImmutable($lastRenewal));
    }

    /**
     * @template T of AbstractProfileTaskMessageHandler
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function handler(string $class, GenshinImpactService $game, ?HoyolabCookieUtilsService $cookieUtils = null): AbstractProfileTaskMessageHandler
    {
        $profile = new HoyoverseGameProfile()
            ->setAccount($this->account)
            ->setGameId(GenshinImpactService::GAME_ID)
            ->setGameName('Genshin Impact')
            ->setGameUid('700000001')
            ->setNickname('Traveler')
            ->setNotificationPlatforms(['telegram']);
        new \ReflectionProperty(HoyoverseGameProfile::class, 'id')->setValue($profile, 7);
        $repository = $this->createStub(HoyoverseGameProfileRepository::class);
        $repository->method('find')->willReturn($profile);

        if ($cookieUtils === null) {
            $cookieUtils = $this->createStub(HoyolabCookieUtilsService::class);
            $cookieUtils->method('tryParseCookie')->willReturn($this->cookie);
        }

        $notificationService = $this->createStub(UnifiedNotificationService::class);
        $notificationService->method('sendToUser')->willReturnCallback(function (User $user, UniversalEmbed $embed): void {
            $this->notifications[] = $embed;
        });

        // One conditional UPDATE: only the worker that changes the flag notifies
        $accountRepository = $this->createStub(HoyoverseAccountRepository::class);
        $accountRepository->method('changeCookieRefreshFailed')->willReturnCallback(fn (HoyoverseAccount $account, bool $failed): bool => !$this->flagSavedByAnotherWorker && $account->isCookieRefreshFailed() !== $failed);

        $handler = new $class($repository, $cookieUtils, new ServiceLocator([GenshinImpactService::GAME_ID => static fn () => $game]), new NullLogger(), $notificationService);
        $handler->setSessionMonitor(new HoyolabSessionMonitor($accountRepository, $notificationService, new MockClock(self::NOW)));

        return $handler;
    }

    private function runStamina(int $retcode): void
    {
        $game = $this->createStub(GenshinImpactService::class);
        $game->method('getStaminaData')->willThrowException(new RetrieveNotesDataException("API returned error retcode [$retcode]")->setHoyolabRetcode($retcode));

        $this->handler(StaminaCheckProfileHandler::class, $game)(new StaminaCheckProfileMessage(7));
    }

    private function runCheckIn(): void
    {
        $game = $this->createStub(GenshinImpactService::class);
        $game->method('checkIn')->willThrowException(new RetrieveSignInfoException('API returned error retcode [-100]: Not logged in')->setHoyolabRetcode(-100));

        $handler = $this->handler(HoyolabCheckInProfileHandler::class, $game);
        $handler->setEmbedFactory(new GameProfileEmbedFactory(new MockClock(self::NOW)));
        $handler(new HoyolabCheckInProfileMessage(7));
    }

    /**
     * The answers measured with invalid tokens on 2026-12-31.
     *
     * @return iterable<string, array{int}>
     */
    public static function refusals(): iterable
    {
        yield 'check-in, Zenless Zone Zero, renewal' => [-100];
        yield 'notes and endgames of Genshin Impact and Honkai: Star Rail' => [10001];
    }

    #[DataProvider('refusals')]
    public function testAPeriodicCheckOfACookieWithoutStokenEndsQuietlyAndTellsTheOwnerOnce(int $retcode): void
    {
        // No exception: no retry and no failed message
        $this->runStamina($retcode);
        $this->runStamina($retcode);

        $this->assertCount(1, $this->notifications);
        $this->assertSame('HoYoLAB Session Expired', $this->notifications[0]->getTitle());
        $this->assertStringContainsString('account #42', (string) $this->notifications[0]->getDescription());
        $this->assertStringContainsString('log in again', (string) $this->notifications[0]->getDescription());
        $this->assertTrue($this->account->isCookieRefreshFailed());
    }

    #[DataProvider('refusals')]
    public function testACookieThatTheNextRenewalReplacesIsNotReported(int $retcode): void
    {
        $this->renewable('2026-12-31 16:00:00');

        $this->runStamina($retcode);

        $this->assertSame([], $this->notifications);
        $this->assertFalse($this->account->isCookieRefreshFailed());
    }

    public function testACookieThatNoRenewalHasReplacedForADayIsReported(): void
    {
        $this->renewable('2026-12-30 16:00:00');

        $this->runStamina(-100);

        $this->assertCount(1, $this->notifications);
    }

    public function testAnotherErrorStillReachesMessenger(): void
    {
        $this->expectException(RetrieveNotesDataException::class);

        $this->runStamina(-1);
    }

    public function testTwoWorkersThatFindTheSameRefusalNotifyItOnce(): void
    {
        $this->flagSavedByAnotherWorker = true;

        $this->runStamina(-100);

        $this->assertSame([], $this->notifications);
    }

    public function testACheckInIsTriedAgainWhileTheCookieCanBeRenewed(): void
    {
        // update_cookie runs at 20:00 too: a retry of some seconds later finds the new cookie
        $this->renewable('2026-12-31 16:00:00');

        $this->expectException(RetrieveSignInfoException::class);

        $this->runCheckIn();
    }

    public function testACheckInIsNotTriedAgainWhenOnlyALoginHelps(): void
    {
        $this->runCheckIn();

        $this->assertCount(1, $this->notifications);
    }

    public function testADiaryPageFailsAtOnceSoThatItsMonthIsMarkedAsFailed(): void
    {
        $game = $this->createStub(GenshinImpactService::class);
        $game->method('getDiaryEntries')->willThrowException(new RetrieveDiaryDataException('API returned error retcode [-100]: Not logged in')->setHoyolabRetcode(-100));
        $handler = $this->handler(SyncDiaryPageProfileHandler::class, $game);
        $months = $this->createStub(HoyoverseDiaryMonthRepository::class);
        $months->method('findMonth')->willReturnCallback(static function (HoyoverseGameProfile $profile): HoyoverseDiaryMonth {
            $month = new HoyoverseDiaryMonth($profile, GameDiaryCurrency::PRIMOGEM, '2026-11');
            $month->start(new \DateTimeImmutable(self::NOW));

            return $month;
        });
        $handler->setMonthRepository($months);

        try {
            $handler(new SyncDiaryPageProfileMessage(7, GameDiaryCurrency::PRIMOGEM, '11', '2026-11', 1));
            $this->fail('The page must fail.');
        } catch (UnrecoverableMessageHandlingException $e) {
            $this->assertStringContainsString('Not logged in', $e->getMessage());
        }

        $this->assertCount(1, $this->notifications);
    }

    public function testAnUnreadableCookieIsASessionToOpenAgain(): void
    {
        $this->cookie = null;

        $this->runStamina(-1);
        $this->runCheckIn();
        $this->assertCount(1, $this->notifications);
    }

    private function runPulls(HoyolabCookieUtilsService $cookieUtils, GenshinImpactService $game): void
    {
        $handler = $this->handler(SyncPullsPageProfileHandler::class, $game, $cookieUtils);
        $handler->setLockFactory(new LockFactory(new InMemoryStore()));
        $handler->setOperationTracker(new PullOperationTracker(new ArrayAdapter(), $this->createStub(HubInterface::class), 'games.test'));
        $handler(new SyncPullsPageProfileMessage(7, '301', '0'));
    }

    public function testARefusedAuthkeyIsReportedBecauseItComesFromTheTokenThatRenewsTheCookie(): void
    {
        $this->renewable('2026-12-31 16:00:00');
        $cookieUtils = $this->createStub(HoyolabCookieUtilsService::class);
        $cookieUtils->method('tryParseCookie')->willReturn($this->cookie);
        $cookieUtils->method('generateAuthKey')->willThrowException(new HoyolabException('Failed to generate authkey')->setHoyolabRetcode(-100));

        // Quietly: the page has marked its banner as failed
        $this->runPulls($cookieUtils, new GenshinImpactService(new NullLogger()));

        $this->assertCount(1, $this->notifications);
    }

    public function testARefusedAuthkeyOfAPastedUrlSaysNothingAboutTheSession(): void
    {
        // getGachaLog answers -100 too, for the authkey: HoyoversePullTrait keeps it in the message only
        $game = self::getStubBuilder(GenshinImpactService::class)->setConstructorArgs([new NullLogger()])->onlyMethods(['fetchPullsPage'])->getStub();
        $game->method('fetchPullsPage')->willThrowException(new HoyolabException('Gacha log API error for Traveler: authkey error (retcode: -100)'));
        $cookieUtils = $this->createStub(HoyolabCookieUtilsService::class);
        $cookieUtils->method('tryParseCookie')->willReturn($this->cookie);
        $cookieUtils->method('generateAuthKey')->willReturn('authkey');

        try {
            $this->runPulls($cookieUtils, $game);
            $this->fail('The page must fail.');
        } catch (HoyolabException) {
        }

        $this->assertSame([], $this->notifications);
    }
}
