<?php

namespace App\Tests\GamesBundle;

use App\GamesBundle\Messenger\PagePaceMiddleware;
use App\GryphlineBundle\Message\Profile\StaminaCheckProfileMessage;
use App\GryphlineBundle\Message\Profile\SyncPullsPageProfileMessage as GryphlinePage;
use App\HoyoverseBundle\Message\Profile\SyncDiaryPageProfileMessage;
use App\HoyoverseBundle\Message\Profile\SyncPullsPageProfileMessage as HoyoversePage;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use App\KurogamesBundle\Message\Profile\ImportConveneRecordsMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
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
