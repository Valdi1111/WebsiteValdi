<?php

namespace App\Tests\HoyoverseBundle\MessageHandler;

use App\HoyoverseBundle\Message\Batch\CodeRedeemBatchMessage;
use App\HoyoverseBundle\Message\Batch\DailiesReminderBatchMessage;
use App\HoyoverseBundle\Message\Batch\ExpeditionsCheckBatchMessage;
use App\HoyoverseBundle\Message\Batch\HoyolabCheckInBatchMessage;
use App\HoyoverseBundle\Message\Batch\RealmCurrencyCheckBatchMessage;
use App\HoyoverseBundle\Message\Batch\ShopStatusCheckBatchMessage;
use App\HoyoverseBundle\Message\Batch\StaminaCheckBatchMessage;
use App\HoyoverseBundle\Message\Batch\WeekliesReminderBatchMessage;
use App\HoyoverseBundle\Message\Profile\CodeRedeemProfileMessage;
use App\HoyoverseBundle\Message\Profile\DailiesReminderProfileMessage;
use App\HoyoverseBundle\Message\Profile\ExpeditionsCheckProfileMessage;
use App\HoyoverseBundle\Message\Profile\HoyolabCheckInProfileMessage;
use App\HoyoverseBundle\Message\Profile\RealmCurrencyCheckProfileMessage;
use App\HoyoverseBundle\Message\Profile\ShopStatusCheckProfileMessage;
use App\HoyoverseBundle\Message\Profile\StaminaCheckProfileMessage;
use App\HoyoverseBundle\Message\Profile\WeekliesReminderProfileMessage;
use App\HoyoverseBundle\MessageHandler\Batch\CodeRedeemBatchHandler;
use App\HoyoverseBundle\MessageHandler\Batch\DailiesReminderBatchHandler;
use App\HoyoverseBundle\MessageHandler\Batch\ExpeditionsCheckBatchHandler;
use App\HoyoverseBundle\MessageHandler\Batch\HoyolabCheckInBatchHandler;
use App\HoyoverseBundle\MessageHandler\Batch\RealmCurrencyCheckBatchHandler;
use App\HoyoverseBundle\MessageHandler\Batch\ShopStatusCheckBatchHandler;
use App\HoyoverseBundle\MessageHandler\Batch\StaminaCheckBatchHandler;
use App\HoyoverseBundle\MessageHandler\Batch\WeekliesReminderBatchHandler;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Message\Batch\SyncPullsBatchMessage;
use App\HoyoverseBundle\Message\Profile\SyncPullsPageProfileMessage;
use App\HoyoverseBundle\MessageHandler\Batch\SyncPullsBatchHandler;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\HoyolabCookieUtilsService;
use App\HoyoverseBundle\Service\Pull\PullOperationTracker;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

class HoyoverseBatchHandlerTest extends TestCase
{
    public function testHoyolabCheckInBatchHandler(): void
    {
        $repo = $this->createMock(HoyoverseGameProfileRepository::class);
        $repo->expects($this->once())
            ->method('findEligibleProfileIds')
            ->with('hoyolabCheckIn', null, null)
            ->willReturn([['id' => 1, 'gameId' => 2]]);

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function ($msg) use (&$dispatched) {
                $dispatched[] = $msg;
                return new Envelope($msg);
            });

        $handler = new HoyolabCheckInBatchHandler($repo, $bus, new NullLogger());
        $handler(new HoyolabCheckInBatchMessage());

        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(HoyolabCheckInProfileMessage::class, $dispatched[0]);
        $this->assertSame(1, $dispatched[0]->getGameProfileId());
    }

    public function testStaminaCheckBatchHandler(): void
    {
        $repo = $this->createMock(HoyoverseGameProfileRepository::class);
        $repo->expects($this->once())
            ->method('findEligibleProfileIds')
            ->with('staminaCheck', null, null)
            ->willReturn([['id' => 2, 'gameId' => 1]]);

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function ($msg) use (&$dispatched) {
                $dispatched[] = $msg;
                return new Envelope($msg);
            });

        $handler = new StaminaCheckBatchHandler($repo, $bus, new NullLogger());
        $handler(new StaminaCheckBatchMessage());

        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(StaminaCheckProfileMessage::class, $dispatched[0]);
        $this->assertSame(2, $dispatched[0]->getGameProfileId());
    }

    public function testDailiesReminderBatchHandler(): void
    {
        $repo = $this->createMock(HoyoverseGameProfileRepository::class);
        $repo->expects($this->once())
            ->method('findEligibleProfileIds')
            ->with('dailiesCheck', null, 'Asia/Shanghai')
            ->willReturn([['id' => 3, 'gameId' => 8]]);

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function ($msg) use (&$dispatched) {
                $dispatched[] = $msg;
                return new Envelope($msg);
            });

        $handler = new DailiesReminderBatchHandler($repo, $bus, new NullLogger());
        $handler(new DailiesReminderBatchMessage('Asia/Shanghai'));

        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(DailiesReminderProfileMessage::class, $dispatched[0]);
        $this->assertSame(3, $dispatched[0]->getGameProfileId());
    }

    public function testWeekliesReminderBatchHandler(): void
    {
        $repo = $this->createMock(HoyoverseGameProfileRepository::class);
        $repo->expects($this->once())
            ->method('findEligibleProfileIds')
            ->with('weekliesCheck', null, 'Europe/Berlin')
            ->willReturn([['id' => 4, 'gameId' => 1]]);

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function ($msg) use (&$dispatched) {
                $dispatched[] = $msg;
                return new Envelope($msg);
            });

        $handler = new WeekliesReminderBatchHandler($repo, $bus, new NullLogger());
        $handler(new WeekliesReminderBatchMessage('Europe/Berlin'));

        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(WeekliesReminderProfileMessage::class, $dispatched[0]);
        $this->assertSame(4, $dispatched[0]->getGameProfileId());
    }

    public function testExpeditionsCheckBatchHandler(): void
    {
        $repo = $this->createMock(HoyoverseGameProfileRepository::class);
        $repo->expects($this->once())
            ->method('findEligibleProfileIds')
            ->with('expeditionsCheck', null, null)
            ->willReturn([['id' => 5, 'gameId' => 2]]);

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function ($msg) use (&$dispatched) {
                $dispatched[] = $msg;
                return new Envelope($msg);
            });

        $handler = new ExpeditionsCheckBatchHandler($repo, $bus, new NullLogger());
        $handler(new ExpeditionsCheckBatchMessage());

        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(ExpeditionsCheckProfileMessage::class, $dispatched[0]);
    }

    public function testRealmCurrencyCheckBatchHandler(): void
    {
        $repo = $this->createMock(HoyoverseGameProfileRepository::class);
        $repo->expects($this->once())
            ->method('findEligibleProfileIds')
            ->with('realmCurrencyCheck', null, null)
            ->willReturn([['id' => 6, 'gameId' => 2]]);

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function ($msg) use (&$dispatched) {
                $dispatched[] = $msg;
                return new Envelope($msg);
            });

        $handler = new RealmCurrencyCheckBatchHandler($repo, $bus, new NullLogger());
        $handler(new RealmCurrencyCheckBatchMessage());

        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(RealmCurrencyCheckProfileMessage::class, $dispatched[0]);
    }

    public function testShopStatusCheckBatchHandler(): void
    {
        $repo = $this->createMock(HoyoverseGameProfileRepository::class);
        $repo->expects($this->once())
            ->method('findEligibleProfileIds')
            ->with('shopStatusCheck', null, null)
            ->willReturn([['id' => 7, 'gameId' => 8]]);

        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function ($msg) use (&$dispatched) {
                $dispatched[] = $msg;
                return new Envelope($msg);
            });

        $handler = new ShopStatusCheckBatchHandler($repo, $bus, new NullLogger());
        $handler(new ShopStatusCheckBatchMessage());

        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(ShopStatusCheckProfileMessage::class, $dispatched[0]);
    }

    public function testProfilesOfTheSameGameStartAFewSecondsApart(): void
    {
        $repo = $this->createStub(HoyoverseGameProfileRepository::class);
        $repo->method('findEligibleProfileIds')->willReturn([['id' => 1, 'gameId' => 2], ['id' => 2, 'gameId' => 6], ['id' => 3, 'gameId' => 2], ['id' => 4, 'gameId' => 2]]);

        $delays = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (HoyolabCheckInProfileMessage $message, array $stamps) use (&$delays): Envelope {
            $envelope = new Envelope($message, $stamps);
            $delays[$message->getGameProfileId()][] = $envelope->last(DelayStamp::class)?->getDelay() ?? 0;

            return $envelope;
        });

        $handler = new HoyolabCheckInBatchHandler($repo, $bus, new NullLogger());
        $handler(new HoyolabCheckInBatchMessage());
        // The worker keeps the handler: the next run starts again from the first profile
        $handler(new HoyolabCheckInBatchMessage());

        $this->assertSame([1 => [0, 0], 2 => [0, 0], 3 => [5000, 5000], 4 => [10000, 10000]], $delays);
    }

    public function testTheNightlyPullsSkipAnAccountWithoutStoken(): void
    {
        $repo = $this->createStub(HoyoverseGameProfileRepository::class);
        $repo->method('findEligibleProfileIds')->willReturn([['id' => 1, 'gameId' => GenshinImpactService::GAME_ID], ['id' => 2, 'gameId' => GenshinImpactService::GAME_ID]]);
        $repo->method('find')->willReturnCallback(static fn (int $id): HoyoverseGameProfile => (new HoyoverseGameProfile())->setAccount((new HoyoverseAccount())->setCookie($id === 1 ? 'stoken' : 'basic')));
        $cookieUtils = $this->createStub(HoyolabCookieUtilsService::class);
        $cookieUtils->method('canAutoRenew')->willReturnCallback(static fn (?string $cookie): bool => $cookie === 'stoken');
        $synced = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (SyncPullsPageProfileMessage $message) use (&$synced): Envelope {
            $synced[] = $message->getGameProfileId();

            return new Envelope($message);
        });
        $tracker = new PullOperationTracker(new ArrayAdapter(), $this->createStub(HubInterface::class), 'games.test');
        $game = new GenshinImpactService(new NullLogger());

        $handler = new SyncPullsBatchHandler($repo, $bus, new NullLogger());
        $handler->setLocatorByGameId(new ServiceLocator([GenshinImpactService::GAME_ID => static fn () => $game]));
        $handler->setOperationTracker($tracker);
        $handler->setCookieUtils($cookieUtils);
        $handler(new SyncPullsBatchMessage());

        $this->assertSame([1], array_values(array_unique($synced)));
        $this->assertCount(\count($game->getGachaConfig()->getBannerTypes()), $synced);
        $this->assertNull($tracker->getActiveOperationForProfile(2), 'No sync that can only fail');
    }
}
