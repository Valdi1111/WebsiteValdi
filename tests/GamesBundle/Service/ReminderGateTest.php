<?php

namespace App\Tests\GamesBundle\Service;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Service\ReminderGate;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class ReminderGateTest extends TestCase
{
    private const array REMINDERS = [ReminderGate::STAMINA, ReminderGate::EXPEDITION, ReminderGate::REALM_CURRENCY, ReminderGate::SHOP_STATUS];

    private ReminderGate $gate;

    protected function setUp(): void
    {
        $this->gate = new ReminderGate(new ArrayAdapter());
    }

    private static function profile(int $id = 1, string $gameBiz = 'hk4e_global'): HoyoverseGameProfile
    {
        $profile = new HoyoverseGameProfile()->setGameBiz($gameBiz);
        new \ReflectionProperty(HoyoverseGameProfile::class, 'id')->setValue($profile, $id);

        return $profile;
    }

    /**
     * One check, as a reminder handler does it.
     */
    private function check(GameProfileInterface $profile, ?int $amount, int $threshold = 180, string $reminder = ReminderGate::STAMINA): bool
    {
        if (!$this->gate->shouldNotify($profile, $reminder, $amount !== null && $amount >= $threshold, $amount)) {
            return false;
        }
        $this->gate->markNotified($profile, $reminder, $amount);

        return true;
    }

    /**
     * @return iterable<string, array{list<?int>, list<bool>}> amounts of the checks in order, which ones notify
     */
    public static function provideChecks(): iterable
    {
        yield 'once while it grows and stays full' => [[170, 180, 184, 200, 200], [false, true, false, false, false]];
        yield 'spent below the threshold, then back' => [[180, 60, 120, 180, 184], [true, false, false, true, false]];
        yield 'spent but still within the threshold: the next check notifies' => [[200, 190, 194, 198], [true, false, true, false]];
        yield 'lower than the previous check, not than the notification' => [[180, 196, 185, 189], [true, false, false, true]];
        yield 'unknown amounts change nothing' => [[180, null, 184, null, 188], [true, false, false, false, false]];
        yield 'unknown amounts do not notify' => [[null, 180], [false, true]];
    }

    /**
     * @param list<?int> $amounts
     * @param list<bool> $expected
     */
    #[DataProvider('provideChecks')]
    public function testAReminderNotifiesOnceUntilTheAmountGoesDown(array $amounts, array $expected): void
    {
        $profile = self::profile();

        self::assertSame($expected, array_map(fn (?int $amount): bool => $this->check($profile, $amount), $amounts));
    }

    public function testANotificationThatFailedIsTriedAgain(): void
    {
        $profile = self::profile();

        self::assertTrue($this->gate->shouldNotify($profile, ReminderGate::STAMINA, true, 200));
        // The sending failed, so markNotified() was not called: the retry of the message notifies
        self::assertTrue($this->gate->shouldNotify($profile, ReminderGate::STAMINA, true, 200));
    }

    public function testEachProfileOfEachProviderAndEachReminderHasItsOwnBlock(): void
    {
        self::assertTrue($this->check(self::profile(1), 200));

        self::assertTrue($this->check(self::profile(2), 200));
        self::assertTrue($this->check(self::profile(1), 200, reminder: ReminderGate::REALM_CURRENCY));

        $endfield = new GryphlineGameProfile()->setGameBiz('endfield');
        new \ReflectionProperty(GryphlineGameProfile::class, 'id')->setValue($endfield, 1);
        self::assertTrue($this->check($endfield, 200));

        self::assertFalse($this->check(self::profile(1), 200));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}> changed fields, reminders armed again
     */
    public static function provideSettings(): iterable
    {
        yield 'stamina switch' => [['staminaCheck'], [ReminderGate::STAMINA]];
        yield 'stamina threshold' => [['staminaThreshold'], [ReminderGate::STAMINA]];
        yield 'expeditions switch' => [['expeditionsCheck'], [ReminderGate::EXPEDITION]];
        yield 'realm currency switch and threshold' => [['realmCurrencyCheck', 'realmCurrencyThreshold'], [ReminderGate::REALM_CURRENCY]];
        yield 'shop switch' => [['shopStatusCheck'], [ReminderGate::SHOP_STATUS]];
        yield 'profile switch' => [['active'], self::REMINDERS];
        yield 'notification platforms' => [['notificationPlatforms'], self::REMINDERS];
        yield 'other fields' => [['nickname', 'dailiesCheck'], []];
    }

    /**
     * @param list<string> $changedFields
     * @param list<string> $rearmed
     */
    #[DataProvider('provideSettings')]
    public function testAChangeOfTheSettingsArmsItsReminder(array $changedFields, array $rearmed): void
    {
        $profile = self::profile();
        foreach (self::REMINDERS as $reminder) {
            self::assertTrue($this->check($profile, 200, reminder: $reminder));
        }

        $this->update($profile, $changedFields);

        self::assertSame($rearmed, array_values(array_filter(self::REMINDERS, fn (string $reminder): bool => $this->check($profile, 200, reminder: $reminder))));
    }

    public function testOtherEntitiesAreIgnored(): void
    {
        $this->expectNotToPerformAssertions();

        $this->update(new User(), ['active']);
    }

    /**
     * @param list<string> $changedFields
     */
    private function update(object $entity, array $changedFields): void
    {
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getEntityChangeSet')->willReturn(array_fill_keys($changedFields, [false, true]));
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);

        $this->gate->postUpdate(new PostUpdateEventArgs($entity, $entityManager));
    }
}
