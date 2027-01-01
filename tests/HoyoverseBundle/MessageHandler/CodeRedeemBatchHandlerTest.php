<?php

namespace App\Tests\HoyoverseBundle\MessageHandler;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\GamesBundle\Entity\GameCode;
use App\GamesBundle\Model\Code\CodeOutcome;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Model\Profile\GameDescriptor;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Service\Code\GameCodes;
use App\GamesBundle\Service\Code\ManualCodeNotifier;
use App\GamesBundle\Service\Code\RedeemCodeNotifier;
use App\GamesBundle\Service\Code\RedeemedCodes;
use App\GamesBundle\Service\Notification\GamesNotifier;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Message\Batch\CodeRedeemBatchMessage;
use App\HoyoverseBundle\Message\Profile\CodeRedeemProfileMessage;
use App\HoyoverseBundle\MessageHandler\Batch\CodeRedeemBatchHandler;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\HonkaiImpact3rdService;
use App\HoyoverseBundle\Service\HoyolabCookieUtilsService;
use App\Tests\GamesBundle\Fixtures\InMemoryGameCodeRepository;
use App\Tests\GamesBundle\Fixtures\InMemoryRedeemedCodeRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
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
    private InMemoryGameCodeRepository $gameCodes;
    private InMemoryRedeemedCodeRepository $redeemedCodes;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->gameCodes = new InMemoryGameCodeRepository();
        $this->redeemedCodes = new InMemoryRedeemedCodeRepository();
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
            ->setParsedRegion('Europe');
        (new \ReflectionProperty(HoyoverseGameProfile::class, 'id'))->setValue($profile, $id);

        return $profile;
    }

    /**
     * @param list<HoyoverseGameProfile> $profiles
     * @param list<string>               $codes
     */
    private function createHandler(array $profiles, bool $manualGame = false, array $codes = ['GENSHINGIFT']): CodeRedeemBatchHandler
    {
        $game = $manualGame ? new HonkaiImpact3rdService(new NullLogger()) : new GenshinImpactService(new NullLogger());
        $source = new MockHttpClient(function () use ($manualGame, $codes): JsonMockResponse {
            ++$this->codeListReads;
            $active = array_map(static fn (string $code): array => ['code' => $code, 'rewards' => ['Primogem x60']], $codes);

            return new JsonMockResponse($manualGame ? ['active' => $active, 'inactive' => []] : $active);
        }, 'https://api.ennead.cc');

        $registry = $this->createStub(GameProfileRegistry::class);
        $registry->method('describe')->willReturn(new GameDescriptor('hoyoverse', $game::getGameBiz(), $manualGame ? 'hi3' : 'gi', $game->getGameName()));

        $repository = $this->createStub(HoyoverseGameProfileRepository::class);
        $repository->method('findEligibleProfiles')->willReturn($profiles);

        $notifier = $this->createStub(GamesNotifier::class);
        $notifier->method('isReachable')->willReturn(true);
        $notifier->method('sendToUser')->willReturnCallback(function (User $user, UniversalEmbed $embed): void {
            $this->notifications[] = $embed;
        });
        $notifier->method('sendToUsers')->willReturnCallback(function (array $users, UniversalEmbed $embed): void {
            $this->groupNotifications[] = [array_map(static fn (User $user): string => (string) $user->getDiscordUserId(), $users), $embed];
        });

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->dispatched[] = $message;

            return new Envelope($message);
        });

        // The cookie parsing itself is covered by HoyolabCookieUtilsServiceTest
        $cookieUtils = $this->createStub(HoyolabCookieUtilsService::class);
        $cookieUtils->method('canRedeemCodes')->willReturnCallback(static fn (?string $cookie): bool => $cookie === self::FULL_COOKIE);

        $clock = new MockClock();
        $gameCodes = new GameCodes($this->gameCodes, $clock);
        $manualCodeNotifier = new ManualCodeNotifier($notifier, new GameProfileEmbedFactory($clock), $gameCodes, $this->memory());

        return new CodeRedeemBatchHandler(
            $repository,
            new ServiceLocator(['game' => static fn () => $game]),
            new NullLogger(),
            new RedeemCodeNotifier($source, $gameCodes, $manualCodeNotifier, $registry),
            $manualCodeNotifier,
            $this->memory(),
            $this->cache,
            $bus,
            $cookieUtils,
        );
    }

    private function memory(): RedeemedCodes
    {
        return new RedeemedCodes([$this->redeemedCodes], new MockClock());
    }

    public function testProfileWithRedemptionTokensIsQueuedForAutomaticRedemption(): void
    {
        ($this->createHandler([self::profile(10, self::FULL_COOKIE)]))(new CodeRedeemBatchMessage());

        $this->assertCount(1, $this->dispatched);
        $this->assertInstanceOf(CodeRedeemProfileMessage::class, $this->dispatched[0]);
        $this->assertSame('GENSHINGIFT', $this->dispatched[0]->getRedeemableCode()->getCode());
        $this->assertSame(['Primogem x60'], $this->dispatched[0]->getRedeemableCode()->getRewards());
        $this->assertSame([], $this->notifications);
        $this->assertSame([], $this->redeemedCodes->outcomes(10), 'Nothing to save before the answer of HoYoverse');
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
        $this->assertSame(['GENSHINGIFT' => CodeOutcome::NotYet->value], $this->redeemedCodes->outcomes(11));
    }

    public function testACodeLeftToThePlayerIsQueuedOnceTheAccountHasTheTokens(): void
    {
        ($this->createHandler([self::profile(14, self::LTOKEN_ONLY_COOKIE)]))(new CodeRedeemBatchMessage());
        ($this->createHandler([self::profile(14, self::FULL_COOKIE)]))(new CodeRedeemBatchMessage());

        $this->assertCount(1, $this->notifications);
        $this->assertCount(1, $this->dispatched);
    }

    public function testCodeAlreadyRedeemedBeforeTheTokensWentMissingIsNotNotified(): void
    {
        $profile = self::profile(13, self::LTOKEN_ONLY_COOKIE);
        $this->memory()->record($profile, new RedeemCode('GENSHINGIFT'), CodeOutcome::Redeemed, 0);

        ($this->createHandler([$profile]))(new CodeRedeemBatchMessage());

        $this->assertSame([], $this->notifications);
        $this->assertSame(['GENSHINGIFT' => CodeOutcome::Redeemed->value], $this->redeemedCodes->outcomes(13));
    }

    public function testACodeThatThePlayerMarkedAsRedeemedIsNeitherSentNorNotified(): void
    {
        $profiles = [self::profile(15, self::FULL_COOKIE), self::profile(16, self::LTOKEN_ONLY_COOKIE)];
        foreach ($profiles as $profile) {
            $this->memory()->confirm($profile, new RedeemCode('GENSHINGIFT'));
        }

        ($this->createHandler($profiles))(new CodeRedeemBatchMessage());

        $this->assertSame(1, $this->codeListReads);
        $this->assertSame([], $this->dispatched);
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
        $this->assertSame(['A', 'B'], $this->gameCodes->announced());
    }

    /**
     * Without a profile of the game the list is not read, so nothing was announced.
     */
    public function testManualCodesReachAProfileAddedAfterTheirFirstRun(): void
    {
        ($this->createHandler([], manualGame: true))(new CodeRedeemBatchMessage());
        ($this->createHandler([self::profile(1, self::FULL_COOKIE)], manualGame: true))(new CodeRedeemBatchMessage());

        $this->assertSame([['u1']], array_column($this->groupNotifications, 0));
    }

    public function testACodeAlreadyAnnouncedIsNotSentForAProfileAddedLater(): void
    {
        $profile = self::profile(1, self::FULL_COOKIE);

        ($this->createHandler([$profile], manualGame: true))(new CodeRedeemBatchMessage());
        ($this->createHandler([$profile, self::profile(2, self::FULL_COOKIE)], manualGame: true))(new CodeRedeemBatchMessage());

        $this->assertSame([['u1']], array_column($this->groupNotifications, 0));
    }

    public function testACodeNotifiedByAnOlderVersionIsNotSentAgain(): void
    {
        // As Version20270101224430 copies it from the cache of that version
        $old = new GameCode('hi3', new RedeemCode('OLD'), new \DateTimeImmutable('2026-12-01'));
        $old->announce(new \DateTimeImmutable('2026-12-01'));
        $old->update(null);
        $this->gameCodes->save([$old]);

        ($this->createHandler([self::profile(1, self::FULL_COOKIE)], manualGame: true, codes: ['OLD', 'NEW']))(new CodeRedeemBatchMessage());

        $this->assertCount(1, $this->groupNotifications);
        $this->assertCount(1, $this->groupNotifications[0][1]->getFields());
        $this->assertStringContainsString('NEW', (string) $this->groupNotifications[0][1]->getFields()[0]->getValue());
        $this->assertTrue($old->isActive());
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
