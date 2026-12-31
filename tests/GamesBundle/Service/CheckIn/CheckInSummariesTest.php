<?php

namespace App\Tests\GamesBundle\Service\CheckIn;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Repository\UserRepository;
use App\GamesBundle\Entity\GamesSettings;
use App\GamesBundle\Message\CheckIn\SendCheckInSummaryMessage;
use App\GamesBundle\Model\CheckIn\CheckInNotification;
use App\GamesBundle\Model\CheckIn\CheckInOutcome;
use App\GamesBundle\Model\CheckIn\CheckInSlot;
use App\GamesBundle\Model\Game\AwardData;
use App\GamesBundle\Model\Game\CheckInResult;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Model\Profile\GameProfileRef;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Repository\GamesSettingsRepository;
use App\GamesBundle\Service\CheckIn\CheckInSummaries;
use App\GamesBundle\Service\Notification\GamesNotifier;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Message\Profile\HoyolabCheckInProfileMessage;
use App\HoyoverseBundle\MessageHandler\Batch\HoyolabCheckInBatchHandler;
use App\HoyoverseBundle\Message\Batch\HoyolabCheckInBatchMessage;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * One message with the check-ins of a user, when the last one has ended.
 */
class CheckInSummariesTest extends TestCase
{
    /** @var list<array{SendCheckInSummaryMessage, int}> message, seconds of delay */
    private array $queued = [];

    /** @var list<UniversalEmbed> */
    private array $sent = [];

    private CheckInNotification $choice = CheckInNotification::Always;

    private bool $databaseFails = false;

    private bool $sendingFails = false;

    private User $user;

    private CheckInSummaries $summaries;

    protected function setUp(): void
    {
        $this->user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($this->user, 5);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (SendCheckInSummaryMessage $message, array $stamps): Envelope {
            $envelope = new Envelope($message, $stamps);
            $this->queued[] = [$message, intdiv((int) $envelope->last(DelayStamp::class)?->getDelay(), 1000)];

            return $envelope;
        });
        $registry = $this->createStub(GameProfileRegistry::class);
        $registry->method('refOf')->willReturnCallback(static fn (GameProfileInterface $profile): GameProfileRef => new GameProfileRef('hoyoverse', (int) $profile->getId()));
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($this->user);
        $settings = $this->createStub(GamesSettingsRepository::class);
        $settings->method('getOrDefault')->willReturnCallback(fn (User $user): GamesSettings => $this->databaseFails
            ? throw new \RuntimeException('MySQL server has gone away')
            : new GamesSettings($user)->setCheckInNotification($this->choice));
        $notifier = $this->createStub(GamesNotifier::class);
        $notifier->method('sendToUser')->willReturnCallback(function (User $user, UniversalEmbed $embed): void {
            if ($this->sendingFails) {
                throw new \RuntimeException('Lost connection to the database');
            }
            $this->sent[] = $embed;
        });

        $this->summaries = new CheckInSummaries(new ArrayAdapter(), new LockFactory(new InMemoryStore()), $bus, $registry, $users, $settings, $notifier, new GameProfileEmbedFactory(new MockClock()));
    }

    private function profile(int $id, string $game): HoyoverseGameProfile
    {
        $profile = new HoyoverseGameProfile()->setAccount(new HoyoverseAccount()->setUser($this->user))->setGameName($game)->setNickname('Traveler')->setGameUid((string) (700000000 + $id));
        new \ReflectionProperty(HoyoverseGameProfile::class, 'id')->setValue($profile, $id);

        return $profile;
    }

    private function open(int $id, string $game, string $task = CheckInSummaries::CHECK_IN): CheckInSlot
    {
        $slot = $this->summaries->open($task, $this->profile($id, $game));
        self::assertNotNull($slot);

        return $slot;
    }

    private static function claimed(string $award = 'Primogem', int $count = 20, int $day = 14): CheckInOutcome
    {
        return CheckInOutcome::fromResult(new CheckInResult()->setTotalSignDay($day)->setAwardData(new AwardData()->setName($award)->setCnt($count)));
    }

    private static function alreadyClaimed(): CheckInOutcome
    {
        return CheckInOutcome::fromResult(new CheckInResult()->setAlreadySignedIn(true)->setTotalSignDay(14));
    }

    /**
     * Handles the summaries queued so far, except the ones of the limit.
     */
    private function runQueue(): void
    {
        [$queued, $this->queued] = [$this->queued, []];
        foreach ($queued as [$message]) {
            if (!$message->isLimit) {
                $this->summaries->send($message);
            }
        }
    }

    public function testTheSummaryGoesWhenTheLastCheckInHasEnded(): void
    {
        $genshin = $this->open(1, 'Genshin Impact');
        $starRail = $this->open(2, 'Honkai: Star Rail');
        $zenless = $this->open(3, 'Zenless Zone Zero');
        self::assertSame([[true, 600]], array_map(static fn (array $entry): array => [$entry[0]->isLimit, $entry[1]], $this->queued), 'One limit for the user');

        $this->summaries->close($starRail, self::alreadyClaimed());
        $this->summaries->close($genshin, self::claimed());
        self::assertCount(1, $this->queued, 'One is still open');

        $this->summaries->close($zenless, CheckInOutcome::problem('captcha, claim it by hand on HoYoLAB'));
        self::assertSame([false, 60], [$this->queued[1][0]->isLimit, $this->queued[1][1]]);
        $this->runQueue();

        self::assertCount(1, $this->sent);
        self::assertSame('Daily Check-In', $this->sent[0]->getTitle());
        self::assertSame(<<<'TEXT'
            ✅ **Genshin Impact**: Primogem ×20 (day 14)
            ✅ **Honkai: Star Rail**: already claimed
            ❌ **Zenless Zone Zero**: captcha, claim it by hand on HoYoLAB
            TEXT, $this->sent[0]->getDescription());

        // The limit finds nothing left
        $this->summaries->send(new SendCheckInSummaryMessage(CheckInSummaries::CHECK_IN, 5, isLimit: true));
        self::assertCount(1, $this->sent);
    }

    public function testTheBatchOfTheOtherProviderJoinsTheSameSummary(): void
    {
        // The only Endfield profile ends before HoYoverse has opened its slots
        $endfield = $this->open(1, 'Arknights: Endfield');
        $this->summaries->close($endfield, self::claimed('T-Creds', 1000));
        $genshin = $this->open(2, 'Genshin Impact');
        $this->runQueue();
        self::assertSame([], $this->sent);

        $this->summaries->close($genshin, self::claimed());
        $this->runQueue();
        self::assertCount(1, $this->sent);
        self::assertStringContainsString('Arknights: Endfield', (string) $this->sent[0]->getDescription());
        self::assertStringContainsString('Genshin Impact', (string) $this->sent[0]->getDescription());
    }

    public function testAfterTheLimitTheSummaryGoesWithWhatThereIsAndTheRestFollows(): void
    {
        $this->summaries->close($this->open(1, 'Genshin Impact'), self::claimed());
        $late = $this->open(2, 'Honkai: Star Rail');

        $this->summaries->send(new SendCheckInSummaryMessage(CheckInSummaries::CHECK_IN, 5, isLimit: true));
        self::assertStringEndsWith('⏳ **Honkai: Star Rail**: no answer yet', (string) $this->sent[0]->getDescription());

        $this->summaries->close($late, self::claimed('Stellar Jade'));
        $this->runQueue();
        self::assertCount(2, $this->sent);
        self::assertSame('✅ **Honkai: Star Rail**: Stellar Jade ×20 (day 14)', $this->sent[1]->getDescription());
    }

    public function testACheckInAnnouncedAsLateIsAlwaysTold(): void
    {
        $this->choice = CheckInNotification::Problems;
        $late = $this->open(1, 'Genshin Impact');
        $this->summaries->send(new SendCheckInSummaryMessage(CheckInSummaries::CHECK_IN, 5, isLimit: true));
        self::assertSame('⏳ **Genshin Impact**: no answer yet', $this->sent[0]->getDescription());

        $this->summaries->close($late, self::alreadyClaimed());
        $this->runQueue();
        self::assertSame('✅ **Genshin Impact**: already claimed', $this->sent[1]->getDescription());
    }

    public function testARunThatStartsAgainKeepsTheRewardOfTheFirstCheckIn(): void
    {
        // A batch that Messenger tries again opens and queues every profile a second time
        $task = CheckInSummaries::MISSED_CHECK_IN;
        $this->summaries->close($this->open(1, 'Genshin Impact', $task), self::claimed());
        $again = $this->open(1, 'Genshin Impact', $task);
        $this->runQueue();
        self::assertSame([], $this->sent, 'The second check-in is still to come');

        $this->summaries->close($again, self::alreadyClaimed());
        $this->runQueue();
        self::assertCount(1, $this->sent);
        self::assertSame('✅ **Genshin Impact**: Primogem ×20 (day 14)', $this->sent[0]->getDescription());
    }

    public function testAFailedCheckInRetriedByHandIsNoLongerAProblem(): void
    {
        $slot = $this->open(1, 'Genshin Impact');
        $other = $this->open(2, 'Honkai: Star Rail');
        $this->summaries->close($slot, CheckInOutcome::problem('the check-in failed, claim it by hand'));
        self::assertTrue($this->summaries->close($slot, self::claimed()));
        $this->summaries->close($other, self::alreadyClaimed());
        self::assertCount(2, $this->queued, 'The limit and one summary');
        $this->runQueue();

        self::assertStringContainsString('✅ **Genshin Impact**: Primogem', (string) $this->sent[0]->getDescription());
    }

    public function testOnlyTheFirstOutcomeCounts(): void
    {
        $slot = $this->open(1, 'Genshin Impact');
        $this->summaries->close($slot, self::claimed());
        $this->summaries->close($slot, CheckInOutcome::problem('session expired'));
        $this->runQueue();

        self::assertCount(1, $this->sent);
        self::assertStringNotContainsString('session', (string) $this->sent[0]->getDescription());
    }

    public function testACheckInThatMessengerGivesUpIsAProblem(): void
    {
        $message = new HoyolabCheckInProfileMessage(1)->withSlot($this->open(1, 'Genshin Impact'));
        $retried = new WorkerMessageFailedEvent(new Envelope($message), 'hoyoverse', new \RuntimeException());
        $retried->setForRetry();

        $this->summaries->onMessageFailed($retried);
        $this->runQueue();
        self::assertSame([], $this->sent);

        $this->summaries->onMessageFailed(new WorkerMessageFailedEvent(new Envelope($message), 'hoyoverse', new \RuntimeException()));
        $this->summaries->onMessageFailed(new WorkerMessageFailedEvent(new Envelope(new HoyolabCheckInProfileMessage(2)), 'hoyoverse', new \RuntimeException()));
        $this->runQueue();
        self::assertSame('❌ **Genshin Impact**: the check-in failed, claim it by hand', $this->sent[0]->getDescription());
    }

    public function testTheMissedCheckInTellsOnlyWhatIsNew(): void
    {
        $this->summaries->close($this->open(1, 'Genshin Impact', CheckInSummaries::MISSED_CHECK_IN), self::alreadyClaimed());
        $this->runQueue();
        self::assertSame([], $this->sent);

        $genshin = $this->open(1, 'Genshin Impact', CheckInSummaries::MISSED_CHECK_IN);
        $starRail = $this->open(2, 'Honkai: Star Rail', CheckInSummaries::MISSED_CHECK_IN);
        $this->summaries->close($genshin, self::alreadyClaimed());
        $this->summaries->close($starRail, self::claimed());
        $this->runQueue();
        self::assertSame('Missed Check-In', $this->sent[0]->getTitle());
        self::assertSame('✅ **Honkai: Star Rail**: Primogem ×20 (day 14)', $this->sent[0]->getDescription());
    }

    public function testAUserCanAskForTheProblemsOnly(): void
    {
        $this->choice = CheckInNotification::Problems;
        $this->summaries->close($this->open(1, 'Genshin Impact'), self::claimed());
        $this->runQueue();
        self::assertSame([], $this->sent);

        $genshin = $this->open(1, 'Genshin Impact');
        $zenless = $this->open(2, 'Zenless Zone Zero');
        $this->summaries->close($genshin, self::claimed());
        $this->summaries->close($zenless, CheckInOutcome::problem('session expired, log in again on the site'));
        $this->runQueue();
        self::assertCount(1, $this->sent);
        self::assertStringContainsString('✅ **Genshin Impact**', (string) $this->sent[0]->getDescription());
    }

    public function testALostSessionWasAlreadyToldAndDoesNotCauseAMessage(): void
    {
        // The check-in of the afternoon would repeat it every day
        $this->summaries->close($this->open(1, 'Genshin Impact', CheckInSummaries::MISSED_CHECK_IN), CheckInOutcome::sessionLost());
        $this->runQueue();
        self::assertSame([], $this->sent);

        $this->choice = CheckInNotification::Problems;
        $this->summaries->close($this->open(1, 'Genshin Impact'), CheckInOutcome::sessionLost());
        $this->runQueue();
        self::assertSame([], $this->sent);

        // In the message of every evening it has its line
        $this->choice = CheckInNotification::Always;
        $this->summaries->close($this->open(1, 'Genshin Impact'), CheckInOutcome::sessionLost());
        $this->runQueue();
        self::assertSame('❌ **Genshin Impact**: session expired, log in again on the site', $this->sent[0]->getDescription());
    }

    public function testACheckInThatNoSummaryWaitsForIsNotTaken(): void
    {
        $slot = $this->open(1, 'Genshin Impact');
        self::assertTrue($this->summaries->close($slot, self::claimed()));
        self::assertTrue($this->summaries->close($slot, self::alreadyClaimed()), 'Tried again before the summary has gone');
        $this->runQueue();

        self::assertFalse($this->summaries->close($slot, self::claimed()), 'A failed message retried by hand');
        self::assertSame([], $this->queued);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function failures(): iterable
    {
        yield 'the settings cannot be read' => ['databaseFails'];
        yield 'the notification cannot be queued' => ['sendingFails'];
    }

    #[DataProvider('failures')]
    public function testAFailureLosesNothing(string $failure): void
    {
        $this->summaries->close($this->open(1, 'Genshin Impact'), self::claimed());
        $message = $this->queued[1][0];

        $this->{$failure} = true;
        try {
            $this->summaries->send($message);
            self::fail('Messenger must try again');
        } catch (\RuntimeException) {
        }

        $this->{$failure} = false;
        $this->summaries->send($message);
        self::assertCount(1, $this->sent);
    }

    public function testThePlayerTellsTwoProfilesOfTheSameGameApart(): void
    {
        // The same nickname on two servers
        $first = $this->open(1, 'Genshin Impact');
        $second = $this->open(2, 'Genshin Impact');
        $this->summaries->close($first, self::claimed());
        $this->summaries->close($second, self::alreadyClaimed());
        $this->runQueue();

        self::assertSame("✅ **Genshin Impact** (Traveler 700000001): Primogem ×20 (day 14)\n✅ **Genshin Impact** (Traveler 700000002): already claimed", $this->sent[0]->getDescription());
    }

    public function testTheBatchGivesEachCheckInItsSlot(): void
    {
        $repository = $this->createStub(HoyoverseGameProfileRepository::class);
        $repository->method('findEligibleProfileIds')->willReturn([['id' => 1, 'gameId' => 2]]);
        $repository->method('find')->willReturn($this->profile(1, 'Genshin Impact'));
        $dispatched = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (HoyolabCheckInProfileMessage $message) use (&$dispatched): Envelope {
            $dispatched[] = $message;

            return new Envelope($message);
        });
        $handler = new HoyolabCheckInBatchHandler($repository, $bus, new NullLogger());
        $handler->setCheckInSummaries($this->summaries);

        $handler(new HoyolabCheckInBatchMessage());

        self::assertEquals(new CheckInSlot('check_in', 5, 'hoyoverse:1'), $dispatched[0]->getSlot());
        self::assertEquals($dispatched[0], unserialize(serialize($dispatched[0])));
    }

    public function testAMessageQueuedBeforeTheSummariesHasNoSlot(): void
    {
        $old = new \ReflectionClass(HoyolabCheckInProfileMessage::class)->newInstanceWithoutConstructor();

        self::assertNull($old->getSlot());
    }
}
