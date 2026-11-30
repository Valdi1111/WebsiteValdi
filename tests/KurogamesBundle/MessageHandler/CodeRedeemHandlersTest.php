<?php

namespace App\Tests\KurogamesBundle\MessageHandler;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Message\Batch\CodeRedeemBatchMessage;
use App\KurogamesBundle\Message\Profile\CodeRedeemProfileMessage;
use App\KurogamesBundle\MessageHandler\Batch\CodeRedeemBatchHandler;
use App\KurogamesBundle\MessageHandler\Profile\CodeRedeemProfileHandler;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use App\KurogamesBundle\Service\Code\RedeemCodeNotifier;
use App\KurogamesBundle\Service\WutheringWavesService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Redeem code notifications (in-game redemption only): once per code and per profile, one notification for the
 * codes a profile has not seen, nothing remembered when nothing was sent. The codes source is a MockHttpClient and
 * the notifier a recording double.
 */
class CodeRedeemHandlersTest extends TestCase
{
    /** The answer of api.ennead.cc/codes/wuwa on 2026-11-28 */
    private const array GIFT = ['code' => 'WUTHERINGGIFT', 'rewards' => ['Astrite x50', 'Medium Energy Bag x2', 'Medium Revival Inhaler x2', 'Premium Resonance Potion x2', 'Shell Credit x15000']];

    /** @var list<array{int, UniversalEmbed, list<string>}> profile id (from the user double), embed, platforms */
    private array $sent = [];

    /** @var list<string> */
    private array $requests = [];

    /** @var list<mixed> body (JSON encoded unless a MockResponse) of each answer of the source, in order */
    private array $answers = [];

    /** @var array<int, true> users whose notification fails */
    private array $failingUsers = [];

    private ArrayAdapter $cache;

    private RedeemCodeNotifier $notifier;

    private WutheringWavesService $game;

    /** @var \SplObjectStorage<User, int> */
    private \SplObjectStorage $userIds;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->userIds = new \SplObjectStorage();
        $this->game = new WutheringWavesService(new NullLogger());

        $client = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->requests[] = $method.' '.$url;
            $answer = array_shift($this->answers) ?? throw new \LogicException('Unexpected request to the codes source.');

            return $answer instanceof MockResponse ? $answer : new MockResponse(json_encode($answer, \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        }, 'https://api.ennead.cc');

        $notificationService = $this->createStub(UnifiedNotificationService::class);
        $notificationService->method('sendToUser')->willReturnCallback(function (User $user, UniversalEmbed $embed, array $platforms): void {
            $id = $this->userIds[$user];
            if (isset($this->failingUsers[$id])) {
                throw new \RuntimeException('Notification platform down.');
            }
            $this->sent[] = [$id, $embed, $platforms];
        });

        $this->notifier = new RedeemCodeNotifier($client, $this->cache, $notificationService, new GameProfileEmbedFactory(new MockClock('2026-11-28 18:00:00', 'UTC')));
    }

    private function profile(int $id): KurogamesGameProfile
    {
        $user = new User();
        $this->userIds[$user] = $id;

        $profile = (new KurogamesGameProfile())
            ->setAccount((new KurogamesAccount())->setUser($user))
            ->setGameBiz(WutheringWavesService::GAME_BIZ)
            ->setGameName('Wuthering Waves')
            ->setGameUid('60000000'.$id)
            ->setNickname('Rover')
            ->setNotificationPlatforms(['discord']);
        (new \ReflectionProperty(KurogamesGameProfile::class, 'id'))->setValue($profile, $id);

        return $profile;
    }

    /**
     * @param list<KurogamesGameProfile> $eligible profiles the repository returns for the "codeRedeem" flag
     */
    private function batch(array $eligible): CodeRedeemBatchHandler
    {
        $repository = $this->createMock(KurogamesGameProfileRepository::class);
        // Only the active profiles with the setting on are asked for: a profile with "code_redeem" off is never read
        $repository->expects($this->atMost(1))->method('findEligibleProfiles')->with('codeRedeem', 'wuwa')->willReturn($eligible);

        $game = $this->game;

        return new CodeRedeemBatchHandler($repository, new ServiceLocator(['wuwa' => static fn (): WutheringWavesService => $game]), $this->notifier, new NullLogger());
    }

    /**
     * @return array<string, string> field name => value, without the three header fields
     */
    private static function codeFields(UniversalEmbed $embed): array
    {
        $fields = [];
        foreach (\array_slice($embed->getFields(), GameProfileEmbedFactory::HEADER_FIELD_COUNT) as $field) {
            $fields[(string) $field->getName()] = (string) $field->getValue();
        }

        return $fields;
    }

    public function testCodesAreReadFromTheSourceOfTheGame(): void
    {
        $this->answers = [[self::GIFT, ['code' => ' SECOND ', 'rewards' => 'oops'], ['rewards' => ['x']], 'junk', self::GIFT]];

        $codes = $this->notifier->fetchCodes($this->game);

        $this->assertSame(['GET https://api.ennead.cc/codes/wuwa'], $this->requests);
        $this->assertSame(['WUTHERINGGIFT', 'SECOND'], array_column($codes, 'code'));
        $this->assertSame(self::GIFT['rewards'], $codes[0]->rewards);
        $this->assertSame([], $codes[1]->rewards);
    }

    public function testMalformedAnswerAndOutageOfTheSourceAreErrors(): void
    {
        $this->answers = [['status' => 'Not Found', 'error' => 'unknown game'], new MockResponse('{"status":"Not Found"}', ['http_code' => 404]), new MockResponse('', ['error' => 'timeout'])];

        try {
            $this->notifier->fetchCodes($this->game);
            $this->fail('An object is not a list of codes.');
        } catch (KurogamesException $e) {
            $this->assertNotInstanceOf(KurogamesUnavailableException::class, $e);
        }

        foreach ([1, 2] as $ignored) {
            try {
                $this->notifier->fetchCodes($this->game);
                $this->fail('An HTTP or transport error must be thrown.');
            } catch (KurogamesUnavailableException) {
            }
        }
    }

    public function testEachEligibleProfileIsNotifiedOncePerCode(): void
    {
        $profiles = [$this->profile(1), $this->profile(2)];
        $this->answers = [[self::GIFT], [self::GIFT], [self::GIFT, ['code' => 'NEWCODE', 'rewards' => ['Astrite x100']]]];

        ($this->batch($profiles))(new CodeRedeemBatchMessage());

        $this->assertSame([1, 2], array_column($this->sent, 0));
        $embed = $this->sent[0][1];
        $this->assertSame('Wuthering Waves - Code Redeem', $embed->getTitle());
        $this->assertStringContainsString('Manual Redemption Required', (string) $embed->getDescription());
        $this->assertStringContainsString('Settings → Other Settings → Redemption Code', (string) $embed->getDescription());
        $this->assertStringContainsString('Union Level 2', (string) $embed->getDescription());
        $this->assertSame(['WUTHERINGGIFT' => implode("\n", self::GIFT['rewards'])], self::codeFields($embed));
        $this->assertSame(['discord'], $this->sent[0][2]);

        // Same codes 15 minutes later: nothing
        ($this->batch($profiles))(new CodeRedeemBatchMessage());
        $this->assertCount(2, $this->sent);

        // A new code: only that one
        ($this->batch($profiles))(new CodeRedeemBatchMessage());
        $this->assertCount(4, $this->sent);
        $this->assertSame(['NEWCODE' => 'Astrite x100'], self::codeFields($this->sent[2][1]));
    }

    public function testFirstRunSendsOneNotificationWithEveryActiveCode(): void
    {
        $this->answers = [[self::GIFT, ['code' => 'B', 'rewards' => []], ['code' => 'C', 'rewards' => ['Astrite x10']]]];

        ($this->batch([$this->profile(1)]))(new CodeRedeemBatchMessage());

        $this->assertCount(1, $this->sent);
        $this->assertSame(['WUTHERINGGIFT', 'B', 'C'], array_keys(self::codeFields($this->sent[0][1])));
        $this->assertSame('Rewards unknown', self::codeFields($this->sent[0][1])['B']);
        $this->assertStringStartsWith('Codes Found', (string) $this->sent[0][1]->getDescription());
    }

    public function testProfileAddedLaterGetsTheActiveCodesWhileTheOthersGetNothing(): void
    {
        $first = $this->profile(1);
        $this->answers = [[self::GIFT], [self::GIFT]];

        ($this->batch([$first]))(new CodeRedeemBatchMessage());
        ($this->batch([$first, $this->profile(2)]))(new CodeRedeemBatchMessage());

        $this->assertSame([1, 2], array_column($this->sent, 0));
    }

    public function testNoEligibleProfileOrNoCodeSendsNothing(): void
    {
        $this->answers = [[self::GIFT], []];

        // Setting off for every profile: the repository returns none
        ($this->batch([]))(new CodeRedeemBatchMessage());
        ($this->batch([$this->profile(1)]))(new CodeRedeemBatchMessage());

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->cache->getValues());
    }

    public function testUnreadableSourceRemembersNothingAndDoesNotThrow(): void
    {
        $profile = $this->profile(1);
        $this->answers = [new MockResponse('', ['http_code' => 503]), ['error' => 'unknown game'], [self::GIFT]];

        ($this->batch([$profile]))(new CodeRedeemBatchMessage());
        ($this->batch([$profile]))(new CodeRedeemBatchMessage());
        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->cache->getValues());

        ($this->batch([$profile]))(new CodeRedeemBatchMessage());
        $this->assertCount(1, $this->sent);
    }

    public function testFailedSendIsRetriedForThatProfileOnly(): void
    {
        $profiles = [$this->profile(1), $this->profile(2), $this->profile(3)];
        $this->answers = [[self::GIFT], [self::GIFT]];
        $this->failingUsers = [2 => true];

        ($this->batch($profiles))(new CodeRedeemBatchMessage());
        $this->assertSame([1, 3], array_column($this->sent, 0));
        $this->assertFalse($this->cache->hasItem(RedeemCodeNotifier::getNotifiedKey(2, 'WUTHERINGGIFT')));

        $this->failingUsers = [];
        ($this->batch($profiles))(new CodeRedeemBatchMessage());
        $this->assertSame([1, 3, 2], array_column($this->sent, 0));
    }

    public function testNotifiedKeysNeverExpireAndAreValidCacheKeys(): void
    {
        $this->assertSame('manual_notified_7_WUTHERINGGIFT', RedeemCodeNotifier::getNotifiedKey(7, 'WUTHERINGGIFT'));

        // A code with characters PSR-6 reserves is still storable
        $this->answers = [[['code' => 'A{B}:C/D@E', 'rewards' => []]], [['code' => 'A{B}:C/D@E', 'rewards' => []]]];
        $profile = $this->profile(1);
        ($this->batch([$profile]))(new CodeRedeemBatchMessage());
        ($this->batch([$profile]))(new CodeRedeemBatchMessage());

        $this->assertCount(1, $this->sent);
    }

    public function testProfileHandlerNotifiesItsProfileWithTheSameRules(): void
    {
        $profile = $this->profile(4);
        $repository = $this->createStub(KurogamesGameProfileRepository::class);
        $repository->method('find')->willReturn($profile);
        $game = $this->game;

        $handler = new CodeRedeemProfileHandler($repository, new ServiceLocator(['wuwa' => static fn (): WutheringWavesService => $game]), new NullLogger(), $this->createStub(UnifiedNotificationService::class));
        $handler->setRedeemCodeNotifier($this->notifier);

        $this->answers = [[self::GIFT], [self::GIFT], new MockResponse('', ['http_code' => 503])];
        $handler(new CodeRedeemProfileMessage(4));
        $handler(new CodeRedeemProfileMessage(4));
        $this->assertSame([4], array_column($this->sent, 0));

        // Source down: thrown, so Messenger retries the message
        $this->expectException(KurogamesUnavailableException::class);
        $handler(new CodeRedeemProfileMessage(4));
    }
}
