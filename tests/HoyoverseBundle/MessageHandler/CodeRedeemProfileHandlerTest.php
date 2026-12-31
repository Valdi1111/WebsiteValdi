<?php

namespace App\Tests\HoyoverseBundle\MessageHandler;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Exception\CodeRedeemFailedException;
use App\HoyoverseBundle\Message\Profile\CodeRedeemProfileMessage;
use App\HoyoverseBundle\MessageHandler\Profile\CodeRedeemProfileHandler;
use App\HoyoverseBundle\Model\RedeemableCode;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\Code\CodeRedeemThrottle;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\Tests\HoyoverseBundle\CookieUtilsStubTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Outcome of a single code redemption: success and uncertain terminal errors notify the user, expected outcomes
 * (already claimed, expired, invalid, region-locked...) are only marked as processed, the cooldown and a HoYoverse that
 * does not answer go back to Messenger and notify once, after two hours, the other refusals go back to Messenger and
 * notify once, at the third.
 */
class CodeRedeemProfileHandlerTest extends TestCase
{
    use CookieUtilsStubTrait;

    private const int PROFILE_ID = 7;
    private const string CODE = 'GENSHINGIFT';
    private const string REDEEMED_KEY = 'redeemed_7_GENSHINGIFT';
    private const string PENDING_KEY = 'pending_7_GENSHINGIFT';

    /** @var list<UniversalEmbed> */
    private array $notifications = [];
    private ArrayAdapter $cache;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->clock = new MockClock('2027-01-02 10:00:00');
        // Queued by the batch handler before dispatching the message
        $pending = $this->cache->getItem(self::PENDING_KEY)->set(true);
        $this->cache->save($pending);
    }

    private static function profile(): HoyoverseGameProfile
    {
        $user = new User();
        $account = (new HoyoverseAccount())->setUser($user)->setCookie('cookie_token_v2=test;');
        $profile = (new HoyoverseGameProfile())
            ->setAccount($account)
            ->setGameId(GenshinImpactService::GAME_ID)
            ->setGameBiz('hk4e_global')
            ->setGameName('Genshin Impact')
            ->setGameUid('700000001')
            ->setNickname('Traveler')
            ->setLevel(60)
            ->setNotificationPlatforms(['telegram']);
        (new \ReflectionProperty(HoyoverseGameProfile::class, 'id'))->setValue($profile, self::PROFILE_ID);

        return $profile;
    }

    /**
     * @param int|null $retcode null redeems the code, otherwise the API answers with this retcode
     */
    private function redeem(?int $retcode, bool $unreachable = false): void
    {
        // Real game service (static getGameId() cannot be stubbed), with the API call replaced
        $genshin = new class(new NullLogger()) extends GenshinImpactService {
            public ?int $retcode = null;
            public bool $unreachable = false;

            public function redeemCode(RuntimeAccountData $account, RedeemableCode $redeemableCode): void
            {
                if ($this->unreachable) {
                    throw new CodeRedeemFailedException('Network exception: Idle timeout reached');
                }
                if ($this->retcode !== null) {
                    throw new CodeRedeemFailedException("API returned error retcode [{$this->retcode}]")
                        ->setHoyolabRetcode($this->retcode)
                        ->setHoyolabMessage('API message');
                }
            }
        };
        $genshin->retcode = $retcode;
        $genshin->unreachable = $unreachable;

        $repository = $this->createStub(HoyoverseGameProfileRepository::class);
        $repository->method('find')->willReturn(self::profile());

        $notificationService = $this->createStub(UnifiedNotificationService::class);
        $notificationService->method('sendToUser')->willReturnCallback(function (User $user, UniversalEmbed $embed): void {
            $this->notifications[] = $embed;
        });

        $handler = new CodeRedeemProfileHandler(
            $repository,
            $this->parsingCookieUtils(),
            new ServiceLocator([GenshinImpactService::GAME_ID => static fn () => $genshin]),
            new NullLogger(),
            $notificationService,
        );
        $handler->setCache($this->cache);
        $handler->setThrottle(new CodeRedeemThrottle($this->cache, new LockFactory(new InMemoryStore()), new MockClock()));
        $handler->setEmbedFactory(new GameProfileEmbedFactory($this->clock));

        $code = (new RedeemableCode())->setCode(self::CODE)->setRewards(['Primogem x60']);
        $handler(new CodeRedeemProfileMessage(self::PROFILE_ID, $code));
    }

    public function testSuccessNotifiesTheRewards(): void
    {
        $this->redeem(null);

        $this->assertCount(1, $this->notifications);
        $this->assertSame('Code Successfully Redeemed!', $this->notifications[0]->getDescription());
        $this->assertTrue($this->cache->hasItem(self::REDEEMED_KEY));
        $this->assertFalse($this->cache->hasItem(self::PENDING_KEY));
    }

    public static function silentRetcodes(): iterable
    {
        yield 'expired' => [-2001];
        yield 'invalid' => [-2003];
        yield 'invalid (genshin.py)' => [-2004];
        yield 'usage limit reached' => [-2006];
        yield 'region not eligible' => [-2008];
        yield 'game level too low' => [-2011];
        yield 'already in use' => [-2017];
        yield 'already used' => [-2018];
        yield 'game level too low (other code)' => [-2021];
    }

    #[DataProvider('silentRetcodes')]
    public function testExpectedOutcomesAreMarkedAsProcessedWithoutNotifying(int $retcode): void
    {
        $this->redeem($retcode);

        $this->assertSame([], $this->notifications);
        $this->assertTrue($this->cache->hasItem(self::REDEEMED_KEY));
        $this->assertFalse($this->cache->hasItem(self::PENDING_KEY));
    }

    public static function terminalRetcodes(): iterable
    {
        yield 'not activated' => [-2014];
        yield 'invalid server/region' => [-2015];
    }

    #[DataProvider('terminalRetcodes')]
    public function testTerminalErrorIsMarkedAsProcessedAndNotified(int $retcode): void
    {
        $this->redeem($retcode);

        $this->assertCount(1, $this->notifications);
        $this->assertStringContainsString("Code Redeem Failed! (API message {$retcode})", $this->notifications[0]->getDescription());
        $this->assertTrue($this->cache->hasItem(self::REDEEMED_KEY));
        $this->assertFalse($this->cache->hasItem(self::PENDING_KEY));
    }

    public function testCooldownIsRetriedWithoutNotifying(): void
    {
        try {
            $this->redeem(-2016);
            $this->fail('The cooldown must reach Messenger, which retries the message.');
        } catch (CodeRedeemFailedException $e) {
            $this->assertSame(-2016, $e->getHoyolabRetcode());
        }

        $this->assertSame([], $this->notifications);
        // Not processed: the next batch run queues the code again
        $this->assertFalse($this->cache->hasItem(self::REDEEMED_KEY));
        $this->assertFalse($this->cache->hasItem(self::PENDING_KEY));
    }

    public function testGameMaintenanceEndsQuietlyAndTheNextBatchQueuesTheCodeAgain(): void
    {
        // The base handler ends the task: no exception for Messenger, so no retry and no failed message
        $this->redeem(10307);

        $this->assertSame([], $this->notifications);
        $this->assertFalse($this->cache->hasItem(self::REDEEMED_KEY));
        $this->assertFalse($this->cache->hasItem(self::PENDING_KEY));
    }

    public function testAnUnreachableHoyoverseIsRetriedWithoutNotifying(): void
    {
        for ($attempt = 1; $attempt <= 3; ++$attempt) {
            try {
                $this->redeem(null, unreachable: true);
                $this->fail('The error must reach Messenger, which retries the message.');
            } catch (CodeRedeemFailedException $e) {
                $this->assertNull($e->getHoyolabRetcode());
            }
        }

        $this->assertSame([], $this->notifications);
        // The next batch run queues the code again
        $this->assertFalse($this->cache->hasItem(self::REDEEMED_KEY));
        $this->assertFalse($this->cache->hasItem(self::PENDING_KEY));
    }

    /**
     * One run of the batch, which queues the code again every 15 minutes.
     */
    private function runWithoutAnswer(?int $retcode = null): void
    {
        try {
            $this->redeem($retcode, unreachable: $retcode === null);
        } catch (CodeRedeemFailedException) {
        }
        $this->clock->modify('+15 minutes');
    }

    /**
     * @return iterable<string, array{int|null}>
     */
    public static function silences(): iterable
    {
        yield 'no answer' => [null];
        yield 'cooldown of the account' => [-2016];
        yield 'maintenance of the game' => [10307];
    }

    #[DataProvider('silences')]
    public function testACodeThatHoyoverseDoesNotTakeForTwoHoursIsReportedOnce(?int $retcode): void
    {
        // 10:00 to 11:45
        for ($run = 1; $run <= 8; ++$run) {
            $this->runWithoutAnswer($retcode);
        }
        $this->assertSame([], $this->notifications);

        // 12:00, then the rest of the day
        for ($run = 1; $run <= 40; ++$run) {
            $this->runWithoutAnswer($retcode);
        }
        $this->assertCount(1, $this->notifications);
        $this->assertStringContainsString('Not Redeemed Yet', (string) $this->notifications[0]->getDescription());
        $fields = implode(' ', array_map(static fn ($field): string => (string) $field->getValue(), $this->notifications[0]->getFields()));
        $this->assertStringContainsString('?code=' . self::CODE, $fields);
        // The next batch run still queues the code
        $this->assertFalse($this->cache->hasItem(self::PENDING_KEY));

        $this->redeem(null);
        $this->assertCount(2, $this->notifications);
        $this->assertSame('Code Successfully Redeemed!', $this->notifications[1]->getDescription());
        $this->assertSame([self::REDEEMED_KEY], array_keys(array_filter($this->cache->getValues(), static fn (mixed $value, string $key): bool => str_ends_with($key, self::CODE), \ARRAY_FILTER_USE_BOTH)));
    }

    public function testAnAnswerStartsTheTwoHoursAgain(): void
    {
        $this->runWithoutAnswer();
        $this->clock->modify('+1 hour');
        $this->runWithoutAnswer(-1);
        $this->clock->modify('+1 hour');
        $this->runWithoutAnswer();

        $this->assertSame([], $this->notifications);
    }

    public function testARefusedCodeNotifiesOnceAtTheThirdAttempt(): void
    {
        // Three attempts of a message, then those of the message of a later run
        foreach ([0, 0, 1, 1, 1, 1] as $attempt => $expectedNotifications) {
            try {
                $this->redeem(-1071);
                $this->fail('The error must reach Messenger, which retries the message.');
            } catch (CodeRedeemFailedException $e) {
                $this->assertSame(-1071, $e->getHoyolabRetcode());
            }
            $this->assertCount($expectedNotifications, $this->notifications, 'After attempt ' . ($attempt + 1));
        }

        $this->assertStringContainsString('Code Redeem Failed! (API message -1071)', (string) $this->notifications[0]->getDescription());
        $this->assertFalse($this->cache->hasItem(self::REDEEMED_KEY));
    }

    public function testARefusedCodeIsNotQueuedAgainForFourHours(): void
    {
        try {
            $this->redeem(-1);
        } catch (CodeRedeemFailedException) {
        }

        $this->assertTrue($this->cache->hasItem(self::PENDING_KEY));
        $expiry = (new \ReflectionProperty(ArrayAdapter::class, 'expiries'))->getValue($this->cache)[self::PENDING_KEY];
        $this->assertEqualsWithDelta(4 * 3600, $expiry - microtime(true), 5);
    }

    public function testARefusalFollowedByASuccessSendsOnlyTheSuccess(): void
    {
        try {
            $this->redeem(-1009);
        } catch (CodeRedeemFailedException) {
        }
        $this->redeem(null);

        $this->assertCount(1, $this->notifications);
        $this->assertSame('Code Successfully Redeemed!', $this->notifications[0]->getDescription());
        $this->assertTrue($this->cache->hasItem(self::REDEEMED_KEY));
        $this->assertFalse($this->cache->hasItem(self::PENDING_KEY));
        $this->assertSame([], array_filter(array_keys($this->cache->getValues()), static fn (string $key): bool => str_starts_with($key, 'failures_')));
    }
}
