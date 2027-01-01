<?php

namespace App\Tests\GryphlineBundle\MessageHandler;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\GamesBundle\Entity\GameCode;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Model\Code\RedeemedCodeInterface;
use App\GamesBundle\Model\Profile\GameDescriptor;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Service\Code\GameCodes;
use App\GamesBundle\Service\Code\ManualCodeNotifier;
use App\GamesBundle\Service\Code\RedeemCodeNotifier;
use App\GamesBundle\Service\Code\RedeemedCodes;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\GryphlineBundle\Entity\GryphlineAccount;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Exception\SkportAuthException;
use App\GryphlineBundle\Exception\SkportUnavailableException;
use App\GryphlineBundle\Message\Batch\CodeRedeemBatchMessage;
use App\GryphlineBundle\Message\Profile\CodeRedeemProfileMessage;
use App\GryphlineBundle\MessageHandler\Batch\CodeRedeemBatchHandler;
use App\GryphlineBundle\MessageHandler\Profile\CodeRedeemProfileHandler;
use App\GryphlineBundle\Repository\GryphlineGameProfileRepository;
use App\GryphlineBundle\Service\ArknightsEndfieldService;
use App\GryphlineBundle\Service\Code\RedemptionQueue;
use App\GryphlineBundle\Service\SkportAuthService;
use App\GryphlineBundle\Service\SkportSignerService;
use App\GryphlineBundle\Service\SkportUtilsService;
use App\Tests\GamesBundle\Fixtures\InMemoryGameCodeRepository;
use App\Tests\GamesBundle\Fixtures\InMemoryRedeemedCodeRepository;
use App\Tests\GamesBundle\GamesNotifierTestTrait;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * Automatic redemption of the Endfield codes: the batch message, then the message of each profile, with the real game
 * service against a fake game-hub.gryphline.com. The answers are those of Gryphline on 2027-01-01, except the success (code 0), which was never seen.
 */
class CodeRedeemHandlersTest extends TestCase
{
    use GamesNotifierTestTrait;

    private const array USED = ['code' => 11005, 'msg' => 'The code has already been used by you.', 'data' => []];
    private const array EXPIRED = ['code' => 11004, 'msg' => 'Event ended', 'data' => []];
    private const array REDEEMED = ['code' => 0, 'msg' => '', 'data' => ['redeemResult' => ['recordId' => '1']]];

    /** @var list<UniversalEmbed> */
    private array $sent = [];

    /** @var list<array<string, mixed>> bodies received by Gryphline */
    private array $redeemed = [];

    /** @var array<string, array<string, mixed>|MockResponse> answer of Gryphline by code */
    private array $answers = [];

    /** @var list<string> active codes of the source */
    private array $codes = [];

    /** Token of the player, or the error of the login */
    private string|\Throwable $token = 'u8-token';

    private bool $loginIsRefused = true;

    private int $logins = 0;

    private ArrayAdapter $cache;

    private InMemoryGameCodeRepository $gameCodes;

    private InMemoryRedeemedCodeRepository $redeemedCodes;

    private MockClock $clock;

    private GryphlineGameProfile $profile;

    /** @var list<GryphlineGameProfile> */
    private array $profiles;

    /** @var list<string> platforms chosen by the players */
    private array $platforms = ['discord'];

    private bool $sendingFails = false;

    /** @var list<CodeRedeemProfileMessage> messages of the last batch */
    private array $queued = [];

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->gameCodes = new InMemoryGameCodeRepository();
        $this->redeemedCodes = new InMemoryRedeemedCodeRepository();
        $this->clock = new MockClock('2027-01-01 12:00:00', 'UTC');
        $this->profile = self::profile(7);
        $this->profiles = [$this->profile];
    }

    private static function profile(int $id): GryphlineGameProfile
    {
        $profile = new GryphlineGameProfile()
            ->setAccount(new GryphlineAccount()->setUser(new User()->setDiscordUserId('u' . $id))->setAccountToken('account-token'))
            ->setGameUid('400000000' . $id)
            ->setServerId('3')
            ->setNickname('Endmin' . $id);
        new \ReflectionProperty(GryphlineGameProfile::class, 'id')->setValue($profile, $id);
        new \ReflectionProperty(GryphlineAccount::class, 'id')->setValue($profile->getAccount(), $id);

        return $profile;
    }

    /**
     * @param int $batches how many batches run before a worker reads the queue of the redemptions
     */
    private function runTask(int $batches = 1, int $secondsBetweenBatches = 0): void
    {
        $gryphline = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('POST https://game-hub.gryphline.com/giftcode/api/redeem', $method . ' ' . $url);
            $this->redeemed[] = $body = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR);
            $answer = $this->answers[$body['code']];

            return $answer instanceof MockResponse ? $answer : new MockResponse(json_encode($answer, \JSON_THROW_ON_ERROR));
        });
        $source = new MockHttpClient(fn (): MockResponse => new MockResponse(json_encode(array_map(static fn (string $code): array => ['code' => $code, 'rewards' => ['Oroberyl x150']], $this->codes), \JSON_THROW_ON_ERROR)), 'https://api.ennead.cc');

        $auth = $this->createStub(SkportAuthService::class);
        $auth->method('getEndfieldU8Token')->willReturnCallback(function (GryphlineAccount $account, string $uid): string {
            ++$this->logins;
            $this->assertStringStartsWith('400000000', $uid);
            if (!$this->token instanceof \Throwable) {
                return $this->token;
            }
            // As the real service does when Gryphline refuses the token of the account
            $account->setTokenRefreshFailed($this->loginIsRefused);

            throw $this->token;
        });
        $game = new ArknightsEndfieldService(new MockHttpClient(), $gryphline, new SkportSignerService(), $auth, new SkportUtilsService(), $this->createStub(DenormalizerInterface::class), $this->createStub(ObjectMapperInterface::class), new NullLogger());

        $repository = $this->createStub(GryphlineGameProfileRepository::class);
        $repository->method('findEligibleProfiles')->willReturn($this->profiles);
        $repository->method('find')->willReturnCallback(fn (int $id): ?GryphlineGameProfile => array_find($this->profiles, static fn (GryphlineGameProfile $profile): bool => $profile->getId() === $id));
        $notifier = $this->gamesNotifier(function (array $recipients, UniversalEmbed $embed): void {
            if ($this->sendingFails) {
                $this->sendingFails = false;

                throw new \RuntimeException('Queue not available.');
            }
            $this->sent[] = $embed;
        }, fn (): array => $this->platforms);
        $embeds = new GameProfileEmbedFactory($this->clock);
        $gameCodes = new GameCodes($this->gameCodes, $this->clock);
        $redeemedCodes = new RedeemedCodes([$this->redeemedCodes], $this->clock);
        $manual = new ManualCodeNotifier($notifier, $embeds, $gameCodes, $redeemedCodes);
        $registry = $this->createStub(GameProfileRegistry::class);
        $registry->method('describe')->willReturn(new GameDescriptor('gryphline', 'endfield', 'ake', 'Arknights: Endfield'));

        $locator = new ServiceLocator(['endfield' => static fn (): ArknightsEndfieldService => $game]);
        $queue = new RedemptionQueue($this->cache);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (CodeRedeemProfileMessage $message): Envelope {
            $this->queued[] = $message;

            return new Envelope($message);
        });

        $this->queued = [];
        $batch = new CodeRedeemBatchHandler($repository, $locator, new RedeemCodeNotifier($source, $gameCodes, $manual, $registry), $redeemedCodes, $queue, $bus, new NullLogger());
        for ($i = 0; $i < $batches; ++$i) {
            $batch(new CodeRedeemBatchMessage());
            $this->clock->sleep($secondsBetweenBatches);
        }

        $handler = new CodeRedeemProfileHandler($repository, $locator, new NullLogger(), $notifier);
        $handler->setRedemptionServices($redeemedCodes, $queue, $manual, $auth, $embeds, $this->cache, $this->clock);
        foreach ($this->queued as $message) {
            try {
                // As the queue gives it back
                $handler(unserialize(serialize($message)));
            } catch (\RuntimeException $e) {
                // The worker keeps the failed message for a retry, and goes on with the next one
                $this->assertSame('Queue not available.', $e->getMessage());
            }
        }
    }

    /**
     * @return list<string> values of the "Code" fields
     */
    private static function codeFields(UniversalEmbed $embed): array
    {
        return array_values(array_map(static fn ($field): string => (string) $field->getValue(), array_filter($embed->getFields(), static fn ($field): bool => $field->getName() === 'Code')));
    }

    public function testANewCodeIsRedeemedOnceAndNotified(): void
    {
        $this->codes = ['NEW', 'USED', 'EXPIRED'];
        $this->answers = ['NEW' => self::REDEEMED, 'USED' => self::USED, 'EXPIRED' => self::EXPIRED];

        $this->runTask();

        $this->assertSame(['channelId' => '6', 'code' => 'NEW', 'confirm' => false, 'platform' => 'Windows', 'serverId' => '3', 'token' => 'u8-token'], $this->redeemed[0]);
        $this->assertSame(1, $this->logins);
        // Only the redeemed code is told: the player can do nothing about the others
        $this->assertCount(1, $this->sent);
        $this->assertSame('Arknights: Endfield - Code Redeem', $this->sent[0]->getTitle());
        $this->assertStringStartsWith('Code Successfully Redeemed!', (string) $this->sent[0]->getDescription());
        $this->assertSame(["`NEW`\nOroberyl x150"], self::codeFields($this->sent[0]));
        $this->assertSame('2027-01-01 12:00:06', $this->clock->now()->format('Y-m-d H:i:s'));
        $this->assertSame(['NEW' => 'redeemed', 'USED' => 'already_used', 'EXPIRED' => 'refused'], $this->redeemedCodes->outcomes(7));
        $this->assertSame([0, 11005, 11004], array_map(static fn (RedeemedCodeInterface $code): ?int => $code->getAnswerCode(), $this->redeemedCodes->codes[7]));
        $this->assertSame(['Oroberyl x150'], $this->redeemedCodes->codes[7][0]->getRewards());

        // 15 minutes later: no login, no call, no message
        $this->runTask();
        $this->assertSame([], $this->queued);
        $this->assertCount(3, $this->redeemed);
        $this->assertSame(1, $this->logins);
        $this->assertCount(1, $this->sent);
    }

    public function testAProfileHasOneMessageInTheQueue(): void
    {
        $this->codes = ['NEW'];
        $this->answers = ['NEW' => self::REDEEMED];

        $this->runTask(batches: 2);

        $this->assertCount(1, $this->queued);
        $this->assertCount(1, $this->redeemed);
    }

    public function testMessagesThatWaitedTogetherSendACodeOnce(): void
    {
        $this->cache = new ArrayAdapter(clock: $this->clock);
        $this->codes = ['NEW'];
        $this->answers = ['NEW' => self::REDEEMED];

        // No worker reads the queue for more than the life of the key
        $this->runTask(batches: 2, secondsBetweenBatches: 1801);

        $this->assertCount(2, $this->queued);
        $this->assertCount(1, $this->redeemed);
        $this->assertCount(1, $this->sent);
    }

    public function testCodesThatNeedThePlayerAreNotifiedOnce(): void
    {
        $this->codes = ['LEVEL', 'NEW'];
        $this->answers = ['LEVEL' => ['code' => 12003, 'msg' => 'not enough'], 'NEW' => self::REDEEMED];

        $this->runTask();
        $this->runTask();

        $this->assertCount(2, $this->redeemed);
        $this->assertCount(1, $this->sent);
        $this->assertSame("Some codes were not redeemed.\nRedeem in game: Settings → Platform & Account → Exchange Code.", $this->sent[0]->getDescription());
        $this->assertSame(["`LEVEL`\nOroberyl x150\nnot enough", "`NEW`\nOroberyl x150"], self::codeFields($this->sent[0]));
        $this->assertSame(['NEW' => 'redeemed', 'LEVEL' => 'by_hand'], $this->redeemedCodes->outcomes(7));
    }

    public function testACodeForLaterAndAServerWithoutAnswerAreTriedAgain(): void
    {
        $this->codes = ['BUSY', 'DOWN', 'NEW'];
        $this->answers = ['BUSY' => ['code' => 12002, 'msg' => 'busy'], 'DOWN' => new MockResponse('', ['http_code' => 502]), 'NEW' => self::REDEEMED];

        $this->runTask();
        // Gryphline does not answer: the other codes wait for the next run
        $this->assertSame(['BUSY', 'DOWN'], array_column($this->redeemed, 'code'));
        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->redeemedCodes->codes);

        $this->answers['BUSY'] = $this->answers['DOWN'] = self::REDEEMED;
        $this->runTask();
        $this->assertCount(1, $this->sent);
        $this->assertCount(3, self::codeFields($this->sent[0]));
    }

    public function testNoOtherCodeIsSentAfterTooManyAttempts(): void
    {
        $this->codes = ['FIRST', 'SECOND'];
        $this->answers = ['FIRST' => ['code' => 15001, 'msg' => 'too frequent'], 'SECOND' => self::REDEEMED];

        $this->runTask();
        $this->assertSame(['FIRST'], array_column($this->redeemed, 'code'));
        $this->assertSame([], $this->redeemedCodes->codes);

        $this->answers['FIRST'] = self::REDEEMED;
        $this->runTask();
        $this->assertSame(['FIRST', 'FIRST', 'SECOND'], array_column($this->redeemed, 'code'));
    }

    public function testACodeLeftToThePlayerIsRememberedOnlyOnceTold(): void
    {
        $this->codes = ['LEVEL'];
        $this->answers = ['LEVEL' => ['code' => 12003, 'msg' => 'not enough']];
        $this->sendingFails = true;

        $this->runTask();
        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->redeemedCodes->codes);
        $this->runTask();
        $this->assertCount(1, $this->sent);
        $this->assertSame(['LEVEL' => 'by_hand'], $this->redeemedCodes->outcomes(7));
        $this->runTask();
        $this->assertCount(2, $this->redeemed);
        $this->assertCount(1, $this->sent);
    }

    public function testACodeLeftToAPlayerThatNothingReachesIsSavedForThePage(): void
    {
        $this->cache = new ArrayAdapter(clock: $this->clock);
        $this->codes = ['LEVEL'];
        $this->answers = ['LEVEL' => ['code' => 12003, 'msg' => 'not enough']];
        $this->platforms = [];

        $this->runTask();
        $this->assertSame(['LEVEL' => 'by_hand'], $this->redeemedCodes->outcomes(7));
        $this->assertSame(12003, $this->redeemedCodes->codes[7][0]->getAnswerCode());

        $this->clock->sleep(86401);
        $this->runTask();
        $this->assertCount(1, $this->redeemed);
    }

    public function testALostLoginNotifiesTheCodesAndRedeemsThemAfterANewLogin(): void
    {
        $this->codes = ['NEW'];
        $this->answers = ['NEW' => self::REDEEMED];
        $this->token = new SkportAuthException('Endfield OAuth grant failed: token expired');
        $account = $this->profile->getAccount();

        $this->runTask();
        $this->assertCount(1, $this->sent);
        $this->assertSame("Code Found - Manual Redemption Required\nThe site cannot redeem codes until you log in to Gryphline again.\nRedeem in game: Settings → Platform & Account → Exchange Code.", $this->sent[0]->getDescription());
        $this->assertSame(["`NEW`\nOroberyl x150"], self::codeFields($this->sent[0]));
        $this->assertSame('(`4000000007`) Endmin7', $this->sent[0]->getFields()[0]->getValue());
        $this->assertSame(['NEW' => 'not_yet'], $this->redeemedCodes->outcomes(7));

        // The renewal of the SKPort session works and clears the flag: the login that was refused is not asked again
        $account->setTokenRefreshFailed(false);
        $this->runTask();
        $this->assertSame(1, $this->logins);
        $this->assertCount(1, $this->sent);

        $account->setAccountToken('another-token');
        $this->token = 'u8-token';
        $this->runTask();
        $this->assertCount(1, $this->redeemed);
        $this->assertCount(2, $this->sent);
        $this->assertStringStartsWith('Code Successfully Redeemed!', (string) $this->sent[1]->getDescription());
        $this->assertSame(['NEW' => 'redeemed'], $this->redeemedCodes->outcomes(7));
    }

    public function testAnErrorThatIsNotARefusedLoginAsksNothingToThePlayer(): void
    {
        $this->codes = ['NEW'];
        $this->answers = ['NEW' => self::REDEEMED];
        $this->token = new SkportAuthException('Endfield binding list request failed: empty list');
        $this->loginIsRefused = false;

        $this->runTask();
        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->redeemedCodes->codes);

        $this->token = 'u8-token';
        $this->runTask();
        $this->assertCount(1, $this->redeemed);
    }

    public function testTheErrorOfAProfileDoesNotStopTheOthers(): void
    {
        $this->profiles = [$this->profile, self::profile(8)];
        $this->codes = ['NEW'];
        $this->answers = ['NEW' => self::REDEEMED];
        $this->sendingFails = true;

        $this->runTask();

        $this->assertCount(2, $this->redeemed);
        $this->assertCount(1, $this->sent);
        $this->assertSame('(`4000000008`) Endmin8', $this->sent[0]->getFields()[0]->getValue());
    }

    public function testACodeThatThePlayerMarkedAsRedeemedIsNotSent(): void
    {
        $this->codes = ['MARKED', 'NEW'];
        $this->answers = ['NEW' => self::REDEEMED];
        new RedeemedCodes([$this->redeemedCodes], $this->clock)->confirm($this->profile, new RedeemCode('MARKED'));

        $this->runTask();

        $this->assertSame(['NEW'], array_column($this->redeemed, 'code'));
    }

    public function testTheCodesOfTheGameAreSavedAndNotAnnounced(): void
    {
        $this->codes = ['NEW'];
        $this->answers = ['NEW' => self::REDEEMED];

        $this->runTask();

        $this->assertSame(['NEW'], array_map(static fn (GameCode $code): string => $code->getCode(), $this->gameCodes->findActive('ake')));
        $this->assertSame([], $this->gameCodes->announced());
    }

    public function testAnOutageOfTheLoginSendsNothing(): void
    {
        $this->codes = ['NEW'];
        $this->token = new SkportUnavailableException();
        $this->loginIsRefused = false;

        $this->runTask();

        $this->assertSame([], $this->redeemed);
        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->redeemedCodes->codes);

        // Nothing was remembered: the next run redeems the code
        $this->token = 'u8-token';
        $this->answers = ['NEW' => self::REDEEMED];
        $this->runTask();
        $this->assertCount(1, $this->redeemed);
    }

    public function testALostLoginNotifiesEveryNewCode(): void
    {
        $this->codes = array_map(static fn (int $i): string => 'CODE' . $i, range(1, 12));
        $this->token = new SkportAuthException('Endfield OAuth grant failed: token expired');

        $this->runTask();

        $this->assertCount(1, $this->sent);
        $this->assertCount(12, self::codeFields($this->sent[0]));
    }

    public function testARunSendsTenCodesAtMost(): void
    {
        $this->codes = array_map(static fn (int $i): string => 'CODE' . $i, range(1, 12));
        $this->answers = array_fill_keys($this->codes, self::REDEEMED);

        $this->runTask();
        $this->assertCount(10, $this->redeemed);
        $this->runTask();
        $this->assertSame($this->codes, array_column($this->redeemed, 'code'));
    }
}
