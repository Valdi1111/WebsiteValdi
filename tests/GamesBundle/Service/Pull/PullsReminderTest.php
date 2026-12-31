<?php

namespace App\Tests\GamesBundle\Service\Pull;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\ElementagamesBundle\Message\Batch\PullsReminderBatchMessage as ElementagamesMessage;
use App\ElementagamesBundle\MessageHandler\Batch\PullsReminderBatchHandler as ElementagamesHandler;
use App\ElementagamesBundle\Repository\ElementagamesGameProfileRepository;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Service\Pull\PullsReminderNotifier;
use App\GryphlineBundle\Message\Batch\PullsReminderBatchMessage as GryphlineMessage;
use App\GryphlineBundle\MessageHandler\Batch\PullsReminderBatchHandler as GryphlineHandler;
use App\GryphlineBundle\Repository\GryphlineGameProfileRepository;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Message\Batch\PullsReminderBatchMessage as HoyoverseMessage;
use App\HoyoverseBundle\MessageHandler\Batch\PullsReminderBatchHandler as HoyoverseHandler;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\HoyolabCookieUtilsService;
use App\KurogamesBundle\Message\Batch\PullsReminderBatchMessage as KurogamesMessage;
use App\KurogamesBundle\MessageHandler\Batch\PullsReminderBatchHandler as KurogamesHandler;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use App\PerfectworldBundle\Message\Batch\PullsReminderBatchMessage as PerfectworldMessage;
use App\PerfectworldBundle\MessageHandler\Batch\PullsReminderBatchHandler as PerfectworldHandler;
use App\PerfectworldBundle\Repository\PerfectworldGameProfileRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The reminder to import the pulls: when it is sent, and the daily task of each provider.
 */
class PullsReminderTest extends KernelTestCase
{
    /** @var list<UniversalEmbed> */
    private array $sent = [];

    private bool $failing = false;

    private MockClock $clock;

    private PullsReminderNotifier $notifier;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-26 18:00:05', date_default_timezone_get());
        $notificationService = $this->createStub(UnifiedNotificationService::class);
        $notificationService->method('sendToUser')->willReturnCallback(function (User $user, UniversalEmbed $embed, array $platforms): void {
            if ($this->failing) {
                throw new \RuntimeException('Notification platform down.');
            }
            self::assertSame(['telegram'], $platforms);
            $this->sent[] = $embed;
        });

        $this->notifier = new PullsReminderNotifier(new GameProfileEmbedFactory($this->clock), $notificationService, $this->createStub(EntityManagerInterface::class), new NullLogger());
    }

    private function profile(?string $importedAt, ?string $remindedAt = null): HoyoverseGameProfile
    {
        $profile = (new HoyoverseGameProfile())
            ->setAccount((new HoyoverseAccount())->setUser((new User())->setTelegramChatId('123')))
            ->setGameName('Honkai: Star Rail')
            ->setNotificationPlatforms(['telegram'])
            ->setPullsReminderSentAt($remindedAt !== null ? new \DateTimeImmutable($remindedAt) : null);
        (new \ReflectionProperty(HoyoverseGameProfile::class, 'lastPullsImportAt'))->setValue($profile, $importedAt !== null ? new \DateTimeImmutable($importedAt) : null);

        return $profile;
    }

    public function testAnImportOf30DaysAgoIsRemindedOnce(): void
    {
        $profile = $this->profile('2026-11-26 21:00:00');

        $this->notifier->remind([$profile]);
        $this->notifier->remind([$profile]);

        self::assertCount(1, $this->sent);
        self::assertSame('Honkai: Star Rail - Pulls Import Reminder', $this->sent[0]->getTitle());
        self::assertStringContainsString('last imported 30 days ago', (string) $this->sent[0]->getDescription());
        self::assertSame('2026-12-26 18:00:05', $profile->getPullsReminderSentAt()?->format('Y-m-d H:i:s'));
    }

    public function testTheReminderIsRepeatedEvery30DaysUntilTheNextImport(): void
    {
        $profile = $this->profile('2026-11-01 10:00:00', '2026-12-01 18:00:09');
        $remindedOn = [];
        for ($day = 0; $day < 60; ++$day) {
            $this->notifier->remind([$profile]);
            if (\count($this->sent) > \count($remindedOn)) {
                $remindedOn[] = $this->clock->now()->format('Y-m-d');
            }
            $this->clock->modify('+1 day');
        }

        self::assertSame(['2026-12-31', '2027-01-30'], $remindedOn);
    }

    public function testAProfileChoosesItsDays(): void
    {
        $weekly = $this->profile('2026-12-19 21:00:00')->setPullsReminderDays(7);
        $this->notifier->remind([$weekly, $this->profile('2026-11-26 21:00:00')->setPullsReminderDays(60)]);

        self::assertCount(1, $this->sent);
        self::assertStringContainsString('last imported 7 days ago', (string) $this->sent[0]->getDescription());

        $this->clock->modify('+6 days');
        $this->notifier->remind([$weekly]);
        self::assertCount(1, $this->sent);

        $this->clock->modify('+1 day');
        $this->notifier->remind([$weekly]);
        self::assertCount(2, $this->sent, 'The same days between two reminders');
    }

    public function testTheDaysStayBetween1And180(): void
    {
        self::assertSame([1, 180, 45], array_map(static fn (int $days): int => (new HoyoverseGameProfile())->setPullsReminderDays($days)->getPullsReminderDays(), [0, 999, 45]));
    }

    public function testANewImportStartsAgainTheCount(): void
    {
        $this->notifier->remind([$this->profile('2026-11-27 10:00:00', '2026-10-15 18:00:00')]);

        self::assertSame([], $this->sent);
    }

    public function testProfilesWithoutADateOrWithoutPlatformsAreSkipped(): void
    {
        $silent = $this->profile('2026-06-01 10:00:00')->setNotificationPlatforms([]);

        $this->notifier->remind([$this->profile(null), $silent]);

        self::assertSame([], $this->sent);
        self::assertNull($silent->getPullsReminderSentAt(), 'Reminded once a platform is chosen');
    }

    public function testAProfileIsNotMarkedAsRemindedUntilOneOfItsPlatformsIsLinked(): void
    {
        $profile = $this->profile('2026-06-01 10:00:00');
        $user = $profile->getAccount()?->getUser();
        self::assertInstanceOf(User::class, $user);

        // Discord is linked, but the profile notifies on Telegram only
        $user->unlinkTelegramAccount()->setDiscordUserId('456');
        $this->notifier->remind([$profile]);
        self::assertSame([], $this->sent);
        self::assertNull($profile->getPullsReminderSentAt());

        $user->setTelegramChatId('123');
        $this->notifier->remind([$profile]);
        self::assertCount(1, $this->sent);
        self::assertNotNull($profile->getPullsReminderSentAt());
    }

    public function testAFailedNotificationIsSentByTheNextRun(): void
    {
        $profile = $this->profile('2026-06-01 10:00:00');
        $this->failing = true;
        $this->notifier->remind([$profile]);
        self::assertNull($profile->getPullsReminderSentAt());

        $this->failing = false;
        $this->notifier->remind([$profile]);
        self::assertCount(1, $this->sent);
    }

    /**
     * @return iterable<string, array{string, class-string, class-string, class-string, bool}>
     */
    public static function providers(): iterable
    {
        yield 'HoYoverse' => ['hoyoverse', HoyoverseMessage::class, HoyoverseHandler::class, HoyoverseGameProfileRepository::class, false];
        yield 'Gryphline' => ['gryphline', GryphlineMessage::class, GryphlineHandler::class, GryphlineGameProfileRepository::class, true];
        yield 'Kuro Games' => ['kurogames', KurogamesMessage::class, KurogamesHandler::class, KurogamesGameProfileRepository::class, false];
        yield 'Perfect World' => ['perfectworld', PerfectworldMessage::class, PerfectworldHandler::class, PerfectworldGameProfileRepository::class, false];
        yield 'Elementa Games' => ['elementagames', ElementagamesMessage::class, ElementagamesHandler::class, ElementagamesGameProfileRepository::class, false];
    }

    /**
     * @param class-string $message
     * @param class-string $handler
     * @param class-string $repositoryClass
     */
    #[DataProvider('providers')]
    public function testEveryProviderRemindsItsActiveProfilesDaily(string $provider, string $message, string $handler, string $repositoryClass, bool $hasSync): void
    {
        $task = static::getContainer()->getParameter($provider . '.tasks')['pulls_reminder'];
        self::assertSame($message, $task['message_class']);
        self::assertSame('0 18 * * *', $task['cron']);

        $repository = $this->createMock($repositoryClass);
        $repository->expects($this->once())->method('findBy')
            ->with(['active' => true, 'pullsReminder' => true] + ($hasSync ? ['syncPulls' => false] : []))
            ->willReturn([$this->profile('2026-11-01 10:00:00')]);
        $arguments = $handler === HoyoverseHandler::class ? [$this->createStub(HoyolabCookieUtilsService::class)] : [];
        (new $handler($repository, $this->notifier, ...$arguments))(new $message());

        self::assertCount(1, $this->sent);
    }

    public function testHoyoverseRemindsAlsoAnAutomaticSyncThatCannotWork(): void
    {
        $cookieUtils = $this->createStub(HoyolabCookieUtilsService::class);
        $cookieUtils->method('canAutoRenew')->willReturnCallback(static fn (?string $cookie): bool => str_contains((string) $cookie, 'stoken_v2'));
        $withStoken = $this->profile('2026-11-01 10:00:00')->setSyncPulls(true);
        $withStoken->getAccount()->setCookie('ltoken_v2=a; stoken_v2=b');
        $withoutStoken = $this->profile('2026-11-01 10:00:00')->setSyncPulls(true);
        $withoutStoken->getAccount()->setCookie('ltoken_v2=a');
        $repository = $this->createStub(HoyoverseGameProfileRepository::class);
        $repository->method('findBy')->willReturn([$withStoken, $withoutStoken]);

        (new HoyoverseHandler($repository, $this->notifier, $cookieUtils))(new HoyoverseMessage());

        self::assertCount(1, $this->sent);
        self::assertNull($withStoken->getPullsReminderSentAt());
        self::assertNotNull($withoutStoken->getPullsReminderSentAt());
    }
}
