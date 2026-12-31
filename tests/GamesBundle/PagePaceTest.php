<?php

namespace App\Tests\GamesBundle;

use App\GamesBundle\Messenger\PagePaceMiddleware;
use App\GryphlineBundle\Message\Batch\SyncPullsBatchMessage as GryphlineBatchMessage;
use App\GryphlineBundle\Message\Profile\StaminaCheckProfileMessage;
use App\GryphlineBundle\Message\Profile\SyncPullsPageProfileMessage as GryphlinePage;
use App\GryphlineBundle\MessageHandler\Batch\SyncPullsBatchHandler as GryphlineBatchHandler;
use App\GryphlineBundle\Repository\GryphlineGameProfileRepository;
use App\GryphlineBundle\Service\ArknightsEndfieldService;
use App\HoyoverseBundle\Message\Batch\SyncPullsBatchMessage as HoyoverseBatchMessage;
use App\HoyoverseBundle\Message\Profile\SyncDiaryPageProfileMessage;
use App\HoyoverseBundle\Message\Profile\SyncPullsPageProfileMessage as HoyoversePage;
use App\HoyoverseBundle\MessageHandler\Batch\SyncPullsBatchHandler as HoyoverseBatchHandler;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\HoyolabCookieUtilsService;
use App\KurogamesBundle\Message\Profile\ImportConveneRecordsMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * The pages of the pulls and of the diary have no delay of their own: the middleware keeps the requests to a game apart,
 * whoever asked for them.
 */
class PagePaceTest extends KernelTestCase
{
    /**
     * @param list<object> $stamps
     *
     * @return int|null milliseconds the message waits in the queue
     */
    private static function delay(PagePaceMiddleware $middleware, object $message, array $stamps = []): ?int
    {
        return $middleware->handle(new Envelope($message, $stamps), new StackMiddleware())->last(DelayStamp::class)?->getDelay();
    }

    private static function middleware(): PagePaceMiddleware
    {
        return new PagePaceMiddleware(new RateLimiterFactory(['id' => 'pace', 'policy' => 'token_bucket', 'limit' => 1, 'rate' => ['interval' => '2 seconds', 'amount' => 1]], new InMemoryStorage()));
    }

    public function testTheSyncsOfTwoPlayersFollowOneAnother(): void
    {
        $middleware = self::middleware();

        $delays = [];
        foreach ([1, 2] as $profileId) {
            foreach (['301', '302', '200'] as $banner) {
                $delays[] = (int) round((self::delay($middleware, new HoyoversePage($profileId, $banner, '0')) ?? 0) / 1000);
            }
        }

        self::assertSame([0, 2, 4, 6, 8, 10], $delays);
        self::assertNull(self::delay($middleware, new GryphlinePage(1, 'char')), 'Another API has its own pace');
    }

    public function testTheNightlySyncsOfTwoPlayersOfAGameFollowOneAnother(): void
    {
        // The batches also start the players a few seconds apart (ProfileSpacing), which must not replace the pace
        $hoyoverseProfiles = $this->createStub(HoyoverseGameProfileRepository::class);
        $hoyoverseProfiles->method('findEligibleProfileIds')->willReturn([['id' => 1, 'gameId' => GenshinImpactService::GAME_ID], ['id' => 2, 'gameId' => GenshinImpactService::GAME_ID]]);
        $cookieUtils = $this->createStub(HoyolabCookieUtilsService::class);
        $cookieUtils->method('canAutoRenew')->willReturn(true);
        $genshin = new GenshinImpactService(new NullLogger());
        $hoyoverse = new HoyoverseBatchHandler($hoyoverseProfiles, $this->bus($hoyoverseDelays), new NullLogger());
        $hoyoverse->setLocatorByGameId(new ServiceLocator([GenshinImpactService::GAME_ID => static fn () => $genshin]));
        $hoyoverse->setCookieUtils($cookieUtils);
        $hoyoverse(new HoyoverseBatchMessage());

        $gryphlineProfiles = $this->createStub(GryphlineGameProfileRepository::class);
        $gryphlineProfiles->method('findEligibleProfileIds')->willReturn([['id' => 1, 'gameBiz' => 'endfield'], ['id' => 2, 'gameBiz' => 'endfield']]);
        $endfield = $this->createStub(ArknightsEndfieldService::class);
        $endfield->method('getSyncStreams')->willReturn(['char' => 'Characters', 'weapon' => 'Weapons']);
        $gryphline = new GryphlineBatchHandler($gryphlineProfiles, $this->bus($gryphlineDelays), new NullLogger());
        $gryphline->setLocatorByGameBiz(new ServiceLocator(['endfield' => static fn () => $endfield]));
        $gryphline(new GryphlineBatchMessage());

        self::assertSame(range(0, 2 * 2 * \count($genshin->getGachaConfig()->getBannerTypes()) - 2, 2), $hoyoverseDelays);
        self::assertSame([0, 2, 4, 6], $gryphlineDelays);
    }

    /**
     * @param list<int>|null $delays filled with the seconds that each message waits
     */
    private function bus(?array &$delays): MessageBusInterface
    {
        $delays = [];
        $middleware = self::middleware();
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message, array $stamps = []) use ($middleware, &$delays): Envelope {
            $delays[] = (int) round((self::delay($middleware, $message, $stamps) ?? 0) / 1000);

            return new Envelope($message);
        });

        return $bus;
    }

    public function testAReceivedOrAlreadyDelayedMessageTakesNoTurn(): void
    {
        $middleware = self::middleware();
        $page = new HoyoversePage(1, '301', '0');

        self::assertNull(self::delay($middleware, $page, [new ReceivedStamp('hoyoverse_pulls')]));
        self::assertSame(3000, self::delay($middleware, $page, [new DelayStamp(3000)]));
        self::assertNull(self::delay($middleware, new StaminaCheckProfileMessage(1)));
        self::assertNull(self::delay($middleware, $page), 'The first turn is still free');
    }

    /**
     * @return iterable<string, array{object, string}>
     */
    public static function pages(): iterable
    {
        yield 'HoYoverse pulls' => [new HoyoversePage(1, '301', '0'), 'hoyoverse_pulls'];
        yield 'HoYoverse diary' => [new SyncDiaryPageProfileMessage(1, GameDiaryCurrency::MORA, '11', '2026-11', 1), 'hoyoverse_diary'];
        yield 'Gryphline pulls' => [new GryphlinePage(1, 'char'), 'gryphline_pulls'];
        yield 'Kuro Games pulls' => [new ImportConveneRecordsMessage('operation', 1, 1), 'kurogames_pulls'];
    }

    #[DataProvider('pages')]
    public function testTheBusOfTheApplicationPacesEveryKindOfPage(object $page, string $transport): void
    {
        $limiter = static::getContainer()->get('limiter.games_page_pace')->create($page::getPaceKey());
        $limiter->reset();
        $queue = new InMemoryTransport();
        static::getContainer()->set('messenger.transport.' . $transport, $queue);
        $bus = static::getContainer()->get(MessageBusInterface::class);

        $bus->dispatch($page);
        $bus->dispatch($page);
        $limiter->reset();

        [$first, $second] = $queue->getSent();
        self::assertNull($first->last(DelayStamp::class));
        self::assertEqualsWithDelta(2000, $second->last(DelayStamp::class)?->getDelay(), 300);
    }
}
