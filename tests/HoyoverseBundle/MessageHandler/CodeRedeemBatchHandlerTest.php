<?php

namespace App\Tests\HoyoverseBundle\MessageHandler;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Service\Code\ManualCodeNotifier;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Message\Batch\CodeRedeemBatchMessage;
use App\HoyoverseBundle\Message\Profile\CodeRedeemProfileMessage;
use App\HoyoverseBundle\MessageHandler\Batch\CodeRedeemBatchHandler;
use App\HoyoverseBundle\Model\RedeemableCode;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\HonkaiImpact3rdService;
use App\HoyoverseBundle\Service\HoyolabCookieUtilsService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Auto-redeemable games: profiles whose account cookie lacks the redemption tokens get a manual-redemption
 * notification (once per code) instead of an API attempt that can only fail. Games without a web redemption: one
 * notification for all the players and all the new codes.
 */
class CodeRedeemBatchHandlerTest extends TestCase
{
    private const string FULL_COOKIE = 'full';
    private const string LTOKEN_ONLY_COOKIE = 'ltoken-only';

    /** @var list<object> */
    private array $dispatched = [];
    /** @var list<UniversalEmbed> */
    private array $notifications = [];
    /** @var list<array{list<string>, UniversalEmbed}> Discord ids of the users, embed */
    private array $groupNotifications = [];
    private int $codeListReads = 0;
    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
    }

    private static function profile(int $id, string $cookie): HoyoverseGameProfile
    {
        $user = (new User())->setDiscordUserId('u' . $id);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 1);
        $account = (new HoyoverseAccount())->setUser($user)->setCookie($cookie);
        $profile = (new HoyoverseGameProfile())
            ->setAccount($account)
            ->setGameId(GenshinImpactService::GAME_ID)
            ->setGameName('Genshin Impact')
            ->setGameUid('700000001')
            ->setNickname('Traveler')
            ->setLevel(60)
            ->setParsedRegion('Europe')
            ->setNotificationPlatforms(['discord']);
        (new \ReflectionProperty(HoyoverseGameProfile::class, 'id'))->setValue($profile, $id);

        return $profile;
    }

    /**
     * @param list<HoyoverseGameProfile> $profiles
     * @param list<string>               $codes
     */
    private function createHandler(array $profiles, bool $manualGame = false, array $codes = ['GENSHINGIFT']): CodeRedeemBatchHandler
    {
        // Real game services (static getGameId() cannot be stubbed), with the code source replaced
        $read = function () use ($codes): array {
            ++$this->codeListReads;

            return array_map(static fn (string $code): RedeemableCode => (new RedeemableCode())->setCode($code)->setRewards(['Primogem x60']), $codes);
        };
        $game = $manualGame
            ? new class(new NullLogger(), $read) extends HonkaiImpact3rdService {
                public function __construct(LoggerInterface $logger, private readonly \Closure $read)
                {
                    parent::__construct($logger);
                }

                public function fetchRedeemableCodes(): array
                {
                    return ($this->read)();
                }
            }
            : new class(new NullLogger(), $read) extends GenshinImpactService {
                public function __construct(LoggerInterface $logger, private readonly \Closure $read)
                {
                    parent::__construct($logger);
                }

                public function fetchRedeemableCodes(): array
                {
                    return ($this->read)();
                }
            };

        $repository = $this->createStub(HoyoverseGameProfileRepository::class);
        $repository->method('findEligibleProfiles')->willReturn($profiles);

        $notificationService = $this->createStub(UnifiedNotificationService::class);
        $notificationService->method('sendToUser')->willReturnCallback(function (User $user, UniversalEmbed $embed): void {
            $this->notifications[] = $embed;
        });
        $notificationService->method('sendToUsers')->willReturnCallback(function (array $recipients, UniversalEmbed $embed): void {
            $this->groupNotifications[] = [array_map(static fn (array $recipient): string => (string) $recipient[0]->getDiscordUserId(), $recipients), $embed];
        });

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->dispatched[] = $message;

            return new Envelope($message);
        });

        // The cookie parsing itself is covered by HoyolabCookieUtilsServiceTest
        $cookieUtils = $this->createStub(HoyolabCookieUtilsService::class);
        $cookieUtils->method('canRedeemCodes')->willReturnCallback(static fn (?string $cookie): bool => $cookie === self::FULL_COOKIE);

        return new CodeRedeemBatchHandler(
            $repository,
            new ServiceLocator(['game' => static fn () => $game]),
            new NullLogger(),
            new ManualCodeNotifier($notificationService, new GameProfileEmbedFactory(new MockClock())),
            $this->cache,
            $bus,
            $cookieUtils,
        );
    }

    public function testProfileWithRedemptionTokensIsQueuedForAutomaticRedemption(): void
    {
        ($this->createHandler([self::profile(10, self::FULL_COOKIE)]))(new CodeRedeemBatchMessage());

        $this->assertCount(1, $this->dispatched);
        $this->assertInstanceOf(CodeRedeemProfileMessage::class, $this->dispatched[0]);
        $this->assertSame([], $this->notifications);
    }

    public function testProfileWithoutRedemptionTokensIsToldToRedeemManuallyOnce(): void
    {
        $handler = $this->createHandler([self::profile(11, self::LTOKEN_ONLY_COOKIE)]);

        $handler(new CodeRedeemBatchMessage());
        $handler(new CodeRedeemBatchMessage());

        $this->assertSame([], $this->dispatched, 'No API attempt without the tokens');
        $this->assertCount(1, $this->notifications, 'One notification per code, not one every 15 minutes');
        $this->assertStringContainsString('Manual Redemption Required', (string) $this->notifications[0]->getDescription());
        $this->assertStringContainsString('Automatic redemption is not configured', (string) $this->notifications[0]->getDescription());
        $fields = implode(' ', array_map(static fn ($field): string => (string) $field->getValue(), $this->notifications[0]->getFields()));
        $this->assertStringContainsString('?code=GENSHINGIFT', $fields, 'Redemption link with the code');
        $this->assertStringContainsString('Primogem x60', $fields);
    }

    public function testCodeAlreadyRedeemedBeforeTheTokensWentMissingIsNotNotified(): void
    {
        $this->cache->save($this->cache->getItem('redeemed_13_GENSHINGIFT')->set(true));

        ($this->createHandler([self::profile(13, self::LTOKEN_ONLY_COOKIE)]))(new CodeRedeemBatchMessage());

        $this->assertSame([], $this->notifications);
    }

    public function testAccountWithoutRedemptionTokensGetsAllTheCodesInOneMessage(): void
    {
        ($this->createHandler([self::profile(12, self::LTOKEN_ONLY_COOKIE)], codes: ['A', 'B', 'C']))(new CodeRedeemBatchMessage());

        $this->assertCount(1, $this->notifications);
        $codes = array_filter($this->notifications[0]->getFields(), static fn ($field): bool => $field->getName() === 'Code');
        $this->assertCount(3, $codes);
    }

    public function testManualCodesGoToEveryPlayerInOneMessage(): void
    {
        $profiles = [self::profile(1, self::FULL_COOKIE), self::profile(2, self::LTOKEN_ONLY_COOKIE)];

        ($this->createHandler($profiles, manualGame: true, codes: ['A', 'B']))(new CodeRedeemBatchMessage());
        ($this->createHandler($profiles, manualGame: true, codes: ['A', 'B']))(new CodeRedeemBatchMessage());

        $this->assertSame([['u1', 'u2']], array_column($this->groupNotifications, 0));
        $this->assertCount(2, $this->groupNotifications[0][1]->getFields());
        $this->assertSame([], $this->notifications);
        $this->assertSame([], $this->dispatched);
    }

    public function testManualCodesReachAProfileAddedAfterTheirFirstRun(): void
    {
        ($this->createHandler([], manualGame: true))(new CodeRedeemBatchMessage());
        ($this->createHandler([self::profile(1, self::FULL_COOKIE)], manualGame: true))(new CodeRedeemBatchMessage());

        $this->assertSame([['u1']], array_column($this->groupNotifications, 0));
    }

    public function testACodeNotifiedByAnOlderVersionIsNotSentAgain(): void
    {
        $this->cache->save($this->cache->getItem(sprintf('manual_redeemed_%d_OLD', HonkaiImpact3rdService::getGameId()))->set(true));

        ($this->createHandler([self::profile(1, self::FULL_COOKIE)], manualGame: true, codes: ['OLD', 'NEW']))(new CodeRedeemBatchMessage());

        $this->assertCount(1, $this->groupNotifications);
        $this->assertCount(1, $this->groupNotifications[0][1]->getFields());
        $this->assertStringContainsString('NEW', (string) $this->groupNotifications[0][1]->getFields()[0]->getValue());
    }

    public function testAProfileWithoutALevelDoesNotStopTheOthers(): void
    {
        $withoutLevel = self::profile(2, self::LTOKEN_ONLY_COOKIE);
        (new \ReflectionProperty(HoyoverseGameProfile::class, 'level'))->setValue($withoutLevel, null);

        ($this->createHandler([$withoutLevel, self::profile(3, self::FULL_COOKIE)]))(new CodeRedeemBatchMessage());

        $this->assertCount(1, $this->notifications);
        $this->assertCount(1, $this->dispatched);
    }

    public function testTheListIsReadOnlyForAGameWithProfiles(): void
    {
        ($this->createHandler([]))(new CodeRedeemBatchMessage());
        $this->assertSame(0, $this->codeListReads);

        ($this->createHandler([self::profile(1, self::FULL_COOKIE)]))(new CodeRedeemBatchMessage());
        $this->assertSame(1, $this->codeListReads);
    }
}
