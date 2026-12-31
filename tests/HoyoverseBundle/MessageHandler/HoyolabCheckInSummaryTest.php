<?php

namespace App\Tests\HoyoverseBundle\MessageHandler;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\CheckIn\CheckInOutcome;
use App\GamesBundle\Model\CheckIn\CheckInSlot;
use App\GamesBundle\Model\Game\AwardData;
use App\GamesBundle\Model\Game\CheckInResult;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Service\CheckIn\CheckInSummaries;
use App\GamesBundle\Service\Notification\GamesNotifier;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Exception\RetrieveSignInfoException;
use App\HoyoverseBundle\Exception\SignInRiskException;
use App\HoyoverseBundle\Message\Profile\HoyolabCheckInProfileMessage;
use App\HoyoverseBundle\Message\Profile\HoyolabMissedCheckInProfileMessage;
use App\HoyoverseBundle\MessageHandler\Profile\HoyolabCheckInProfileHandler;
use App\HoyoverseBundle\MessageHandler\Profile\HoyolabMissedCheckInProfileHandler;
use App\HoyoverseBundle\Model\ParsedCookie;
use App\HoyoverseBundle\Repository\HoyoverseAccountRepository;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\HoyolabCookieUtilsService;
use App\HoyoverseBundle\Service\HoyolabSessionMonitor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * What the check-ins of HoYoLAB tell to the summary of the user, and when they send a notification of their own.
 */
class HoyolabCheckInSummaryTest extends TestCase
{
    /** @var list<CheckInOutcome> */
    private array $outcomes = [];

    private int $ownNotifications = 0;

    private function runCheckIn(string $handlerClass, CheckInResult|\Throwable $answer, bool $isAwaited = true, bool $hasSlot = true): void
    {
        $account = new HoyoverseAccount()->setUser(new User())->setCookieRefreshFailed(true);
        $profile = new HoyoverseGameProfile()->setAccount($account)->setGameId(GenshinImpactService::GAME_ID)->setGameName('Genshin Impact')->setGameUid('700000001');
        $repository = $this->createStub(HoyoverseGameProfileRepository::class);
        $repository->method('find')->willReturn($profile);
        $cookieUtils = $this->createStub(HoyolabCookieUtilsService::class);
        $cookieUtils->method('tryParseCookie')->willReturn(new ParsedCookie());
        $game = $this->createStub(GenshinImpactService::class);
        $answer instanceof \Throwable ? $game->method('checkIn')->willThrowException($answer) : $game->method('checkIn')->willReturn($answer);
        $notifier = $this->createStub(GamesNotifier::class);
        $notifier->method('sendToUser')->willReturnCallback(function (): void {
            $this->ownNotifications++;
        });
        $summaries = $this->createStub(CheckInSummaries::class);
        $summaries->method('close')->willReturnCallback(function (CheckInSlot $slot, CheckInOutcome $outcome) use ($isAwaited): bool {
            $this->outcomes[] = $outcome;

            return $isAwaited;
        });

        $clock = new MockClock();
        $handler = new $handlerClass($repository, $cookieUtils, new ServiceLocator([GenshinImpactService::GAME_ID => static fn () => $game]), new NullLogger(), $notifier);
        $handler->setSessionMonitor(new HoyolabSessionMonitor($this->createStub(HoyoverseAccountRepository::class), $notifier, $clock));
        $handler->setEmbedFactory(new GameProfileEmbedFactory($clock));
        $handler->setCheckInSummaries($summaries);

        $message = $handlerClass === HoyolabCheckInProfileHandler::class ? new HoyolabCheckInProfileMessage(7) : new HoyolabMissedCheckInProfileMessage(7);
        $handler($message->withSlot($hasSlot ? new CheckInSlot('check_in', 5, 'hoyoverse:7') : null));
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function handlers(): iterable
    {
        yield 'check-in' => [HoyolabCheckInProfileHandler::class];
        yield 'missed check-in' => [HoyolabMissedCheckInProfileHandler::class];
    }

    private static function claimed(): CheckInResult
    {
        return new CheckInResult()->setResult('OK')->setTotalSignDay(14)->setAwardData(new AwardData()->setName('Primogem')->setCnt(20));
    }

    #[DataProvider('handlers')]
    public function testTheOutcomeGoesInTheSummaryOnly(string $handler): void
    {
        $this->runCheckIn($handler, self::claimed());

        self::assertSame('Primogem ×20 (day 14)', $this->outcomes[0]->text);
        self::assertSame(0, $this->ownNotifications);
    }

    #[DataProvider('handlers')]
    public function testACaptchaIsAProblemOfTheSummary(string $handler): void
    {
        $this->runCheckIn($handler, new SignInRiskException('captcha'));

        self::assertSame('captcha, claim it by hand on HoYoLAB', $this->outcomes[0]->text);
        self::assertSame(0, $this->ownNotifications);
    }

    #[DataProvider('handlers')]
    public function testALostSessionClosesTheSlot(string $handler): void
    {
        $this->runCheckIn($handler, new RetrieveSignInfoException('Not logged in')->setHoyolabRetcode(-100));

        self::assertEquals([CheckInOutcome::sessionLost()], $this->outcomes);
    }

    #[DataProvider('handlers')]
    public function testACheckInThatMessengerTriesAgainLeavesTheSlotOpen(string $handler): void
    {
        try {
            $this->runCheckIn($handler, new RetrieveSignInfoException('Too many requests')->setHoyolabRetcode(-500001));
            self::fail('Messenger must try again');
        } catch (RetrieveSignInfoException) {
        }

        self::assertSame([], $this->outcomes);
    }

    #[DataProvider('handlers')]
    public function testWithoutASummaryTheCheckInSendsItsOwnNotification(string $handler): void
    {
        $this->runCheckIn($handler, self::claimed(), hasSlot: false);
        self::assertSame(1, $this->ownNotifications, 'Run by hand');

        $this->runCheckIn($handler, self::claimed(), isAwaited: false);
        self::assertSame(2, $this->ownNotifications, 'Failed message retried after the summary');
    }
}
