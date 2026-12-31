<?php

namespace App\Tests\HoyoverseBundle\MessageHandler;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Service\Notification\GamesNotifier;
use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\GamesBundle\Model\GameNotes\GameNotesStamina;
use App\GamesBundle\Model\GameNotes\GameNotesStateMetric;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Presenter\StaminaPresenter;
use App\GamesBundle\Service\DurationFormatter;
use App\GamesBundle\Service\ReminderGate;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Message\Profile\ExpeditionsCheckProfileMessage;
use App\HoyoverseBundle\Message\Profile\RealmCurrencyCheckProfileMessage;
use App\HoyoverseBundle\Message\Profile\ShopStatusCheckProfileMessage;
use App\HoyoverseBundle\Message\Profile\StaminaCheckProfileMessage;
use App\HoyoverseBundle\MessageHandler\Profile\AbstractProfileTaskMessageHandler;
use App\HoyoverseBundle\MessageHandler\Profile\ExpeditionsCheckProfileHandler;
use App\HoyoverseBundle\MessageHandler\Profile\RealmCurrencyCheckProfileHandler;
use App\HoyoverseBundle\MessageHandler\Profile\ShopStatusCheckProfileHandler;
use App\HoyoverseBundle\MessageHandler\Profile\StaminaCheckProfileHandler;
use App\HoyoverseBundle\Model\Notes\GameNotesExpeditions;
use App\HoyoverseBundle\Model\Notes\GameNotesRealm;
use App\HoyoverseBundle\Model\Notes\ZenlessZoneZeroVhsSale;
use App\HoyoverseBundle\Presenter\ExpeditionsPresenter;
use App\HoyoverseBundle\Presenter\RealmCurrencyPresenter;
use App\HoyoverseBundle\Presenter\ShopStatusPresenter;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\ZenlessZoneZeroService;
use App\Tests\HoyoverseBundle\CookieUtilsStubTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * The reminders that check every 30 or 60 minutes, over several checks: one notification until the player acts.
 */
class RepeatingRemindersTest extends TestCase
{
    use CookieUtilsStubTrait;

    private int $sent = 0;

    private bool $sendingFails = false;

    private bool $isReachable = true;

    /**
     * @param list<object> $states data of the notes at each check, in order
     */
    private function handler(string $class, string $gameClass, string $getter, array $states): AbstractProfileTaskMessageHandler
    {
        $account = new HoyoverseAccount();
        $account->setUser(new User());
        $account->setCookie('ltoken_v2=test; ltuid_v2=123;');
        $profile = new HoyoverseGameProfile()
            ->setAccount($account)
            ->setGameId(1)
            ->setGameUid('100000001')
            ->setGameName('Game')
            ->setStaminaThreshold(180)
            ->setRealmCurrencyThreshold(-1);

        $repository = $this->createStub(HoyoverseGameProfileRepository::class);
        $repository->method('find')->willReturn($profile);

        $game = $this->createStub($gameClass);
        $game->method($getter)->willReturnOnConsecutiveCalls(...$states);
        $locator = $this->createStub(ServiceCollectionInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($game);

        $notificationService = $this->createStub(GamesNotifier::class);
        $notificationService->method('sendToUser')->willReturnCallback(function (): void {
            if ($this->sendingFails) {
                throw new \RuntimeException('Discord is down');
            }
            ++$this->sent;
        });
        $notificationService->method('isReachable')->willReturnCallback(fn (): bool => $this->isReachable);

        $handler = new $class($repository, $this->parsingCookieUtils(), $locator, new NullLogger(), $notificationService);
        $handler->setReminderGate(new ReminderGate(new ArrayAdapter()));

        $embedFactory = new GameProfileEmbedFactory(new MockClock());
        match (true) {
            $handler instanceof StaminaCheckProfileHandler => $handler->setStaminaPresenter(new StaminaPresenter($embedFactory, new DurationFormatter())),
            $handler instanceof ExpeditionsCheckProfileHandler => $handler->setExpeditionsPresenter(new ExpeditionsPresenter($embedFactory, new DurationFormatter())),
            $handler instanceof RealmCurrencyCheckProfileHandler => $handler->setRealmCurrencyPresenter(new RealmCurrencyPresenter($embedFactory, new DurationFormatter())),
            $handler instanceof ShopStatusCheckProfileHandler => $handler->setShopStatusPresenter(new ShopStatusPresenter($embedFactory)),
        };

        return $handler;
    }

    private static function stamina(?int $current): GameNotesStamina
    {
        return new GameNotesStamina()->setCurrentStamina($current)->setMaxStamina(200);
    }

    private static function realm(?int $current): GameNotesRealm
    {
        return new GameNotesRealm()->setCurrentCoin($current)->setMaxCoin(2400);
    }

    private static function expeditions(string ...$statuses): GameNotesExpeditions
    {
        $expeditions = new GameNotesExpeditions();
        foreach ($statuses as $status) {
            $expeditions->addExpedition(null, $status, $status === 'finished' ? 0 : 3600);
        }

        return $expeditions;
    }

    private static function shop(?ZenlessZoneZeroVhsSale $state): GameNotesStateMetric
    {
        return new GameNotesStateMetric()->setName('Shop Status')->setCurrentValue($state)->setTargetValue(ZenlessZoneZeroVhsSale::DONE);
    }

    /**
     * @return iterable<string, array{class-string, class-string, string, ProfileTaskMessageInterface, list<object>, list<int>}>
     */
    public static function provideReminders(): iterable
    {
        yield 'stamina' => [
            StaminaCheckProfileHandler::class, GenshinImpactService::class, 'getStaminaData', new StaminaCheckProfileMessage(1),
            [self::stamina(184), self::stamina(188), self::stamina(null), self::stamina(192), self::stamina(20), self::stamina(180), self::stamina(184)],
            [1, 1, 1, 1, 1, 2, 2],
        ];
        yield 'realm currency' => [
            RealmCurrencyCheckProfileHandler::class, GenshinImpactService::class, 'getRealmData', new RealmCurrencyCheckProfileMessage(1),
            [self::realm(2400), self::realm(2400), self::realm(null), self::realm(100), self::realm(2400)],
            [1, 1, 1, 1, 2],
        ];
        yield 'expeditions' => [
            ExpeditionsCheckProfileHandler::class, GenshinImpactService::class, 'getExpeditionsData', new ExpeditionsCheckProfileMessage(1),
            // Collected and not sent out again (or not reported), then sent out again
            [self::expeditions('finished', 'finished'), self::expeditions('finished', 'finished'), self::expeditions(), self::expeditions('finished', 'finished'), self::expeditions('ongoing', 'finished'), self::expeditions('finished', 'finished')],
            [1, 1, 1, 1, 1, 2],
        ];
        yield 'video store' => [
            ShopStatusCheckProfileHandler::class, ZenlessZoneZeroService::class, 'getShopStatusData', new ShopStatusCheckProfileMessage(1),
            [self::shop(ZenlessZoneZeroVhsSale::DONE), self::shop(ZenlessZoneZeroVhsSale::DONE), self::shop(null), self::shop(ZenlessZoneZeroVhsSale::DONE), self::shop(ZenlessZoneZeroVhsSale::DOING), self::shop(ZenlessZoneZeroVhsSale::DONE)],
            [1, 1, 1, 1, 1, 2],
        ];
    }

    /**
     * @param list<object> $states
     * @param list<int>    $expectedSent notifications sent up to each check
     */
    #[DataProvider('provideReminders')]
    public function testOneNotificationUntilThePlayerActs(string $class, string $gameClass, string $getter, ProfileTaskMessageInterface $message, array $states, array $expectedSent): void
    {
        $handler = $this->handler($class, $gameClass, $getter, $states);

        $sent = [];
        foreach ($states as $ignored) {
            $handler($message);
            $sent[] = $this->sent;
        }

        self::assertSame($expectedSent, $sent);
    }

    public function testAFailedNotificationIsSentByTheRetry(): void
    {
        $handler = $this->handler(StaminaCheckProfileHandler::class, GenshinImpactService::class, 'getStaminaData', [self::stamina(190), self::stamina(190), self::stamina(190)]);

        $this->sendingFails = true;
        try {
            $handler(new StaminaCheckProfileMessage(1));
            self::fail('The error must reach Messenger.');
        } catch (\RuntimeException) {
        }

        $this->sendingFails = false;
        $handler(new StaminaCheckProfileMessage(1));
        $handler(new StaminaCheckProfileMessage(1));

        self::assertSame(1, $this->sent);
    }

    public function testAReminderThatCouldNotArriveGoesWhenTheUserCanReceiveIt(): void
    {
        $handler = $this->handler(StaminaCheckProfileHandler::class, GenshinImpactService::class, 'getStaminaData', [self::stamina(200), self::stamina(200), self::stamina(200)]);

        // No account linked: the notifier sends to nobody
        $this->isReachable = false;
        $handler(new StaminaCheckProfileMessage(1));
        $this->sent = 0;

        $this->isReachable = true;
        $handler(new StaminaCheckProfileMessage(1));
        $handler(new StaminaCheckProfileMessage(1));

        self::assertSame(1, $this->sent);
    }
}
