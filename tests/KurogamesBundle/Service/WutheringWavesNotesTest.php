<?php

namespace App\Tests\KurogamesBundle\Service;

use App\GamesBundle\Model\Game\HasDailiesInterface;
use App\GamesBundle\Model\Game\HasNotesInterface;
use App\GamesBundle\Model\Game\HasStaminaInterface;
use App\GamesBundle\Model\Game\HasWeekliesInterface;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Model\Game\HasCodeNotificationsInterface;
use App\KurogamesBundle\Model\Notes\WutheringWavesNotes;
use App\KurogamesBundle\Model\RuntimeAccountData;
use App\KurogamesBundle\Service\KurogamesSessionService;
use App\KurogamesBundle\Service\Sdk\KurogamesSdkClient;
use App\KurogamesBundle\Service\WutheringWavesService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * Role data (queryRole "Base") of Wuthering Waves: parsing, the stamina, dailies and weeklies views, and the
 * per-profile notes cache. The session service and the SDK client are doubles: no request leaves the test.
 */
class WutheringWavesNotesTest extends TestCase
{
    /** 2026-11-29 05:12:43 UTC, the value observed on the live account with 120/240 at 17:14 UTC the day before */
    private const int FULL_AT_MS = 1795929163736;

    /** @var list<array{string, string, string}> oauth code, player id and region of each queryRole call */
    private array $queries = [];

    /** @var list<array<string, mixed>|\Throwable> */
    private array $answers = [];

    private MockClock $clock;

    private function createService(): WutheringWavesService
    {
        $session = $this->createStub(KurogamesSessionService::class);
        $session->method('getOauthCode')->willReturn('OAUTH');

        $sdk = $this->createStub(KurogamesSdkClient::class);
        $sdk->method('queryRole')->willReturnCallback(function (string $oauthCode, int|string $playerId, string $region): array {
            $this->queries[] = [$oauthCode, (string) $playerId, $region];
            $answer = array_shift($this->answers) ?? throw new \LogicException('Unexpected queryRole call.');

            return $answer instanceof \Throwable ? throw $answer : $answer;
        });

        $this->clock = new MockClock('2026-11-28 17:14:00', 'UTC');
        $service = new WutheringWavesService(new NullLogger());
        $service->setNotesCache(new ArrayAdapter(300));
        $service->setNotesClock($this->clock);
        $service->setNotesApi($session, $sdk);

        return $service;
    }

    private static function account(?int $profileId = 9, ?string $region = 'Europe'): RuntimeAccountData
    {
        $profile = (new KurogamesGameProfile())
            ->setAccount(new KurogamesAccount())
            ->setGameBiz(WutheringWavesService::GAME_BIZ)
            ->setGameUid('600000001')
            ->setRegion($region);
        if (null !== $profileId) {
            (new \ReflectionProperty(KurogamesGameProfile::class, 'id'))->setValue($profile, $profileId);
        }

        return (new RuntimeAccountData())->setGameProfile($profile);
    }

    /**
     * @param array<string, mixed> $base
     *
     * @return array<string, mixed> a queryRole payload, with the blocks the notes ignore
     */
    private static function role(array $base = []): array
    {
        return [
            'Base' => $base + [
                'Name' => 'Rover',
                'Level' => 60,
                'Energy' => 120,
                'MaxEnergy' => 240,
                'EnergyRecoverTime' => self::FULL_AT_MS,
                'StoreEnergy' => 420,
                'MaxStoreEnergy' => 480,
                'StoreEnergyRecoverTime' => 0,
                'Liveness' => 60,
                'LivenessMaxCount' => 100,
                'LivenessUnlock' => true,
                'WeeklyInstCount' => 3,
            ],
            'BattlePass' => ['Level' => 0, 'WeekExp' => 0, 'WeekMaxExp' => 12000],
            'MusicData' => [],
        ];
    }

    public function testServiceHasTheReminderCapabilities(): void
    {
        $service = new WutheringWavesService(new NullLogger());

        foreach ([HasNotesInterface::class, HasStaminaInterface::class, HasDailiesInterface::class, HasWeekliesInterface::class, HasCodeNotificationsInterface::class] as $capability) {
            $this->assertInstanceOf($capability, $service);
        }
        $this->assertSame(240, $service->getMaxStamina());
        $this->assertSame(360, $service->getRegenRate());
        $this->assertSame(WutheringWavesNotes::class, $service->getNotesClass());
        $this->assertSame('/codes/wuwa', $service->getRedeemCodesPath());
    }

    public function testNotesAreParsedFromTheBaseBlock(): void
    {
        $notes = WutheringWavesNotes::fromBase(self::role()['Base']);

        $this->assertSame(120, $notes->energy);
        $this->assertSame(240, $notes->maxEnergy);
        $this->assertSame('2026-11-29 05:12:43', $notes->getEnergyFullAt()?->format('Y-m-d H:i:s'));
        $this->assertSame(420, $notes->storeEnergy);
        $this->assertSame(480, $notes->maxStoreEnergy);
        $this->assertNull($notes->getStoreEnergyFullAt());
        $this->assertSame(60, $notes->liveness);
        $this->assertSame(100, $notes->livenessMax);
        $this->assertTrue($notes->livenessUnlocked);
        $this->assertSame(3, $notes->weeklyChallengesLeft);
    }

    public function testMissingOrMalformedFieldsAreUnknown(): void
    {
        $notes = WutheringWavesNotes::fromBase(['Energy' => '180', 'MaxEnergy' => null, 'Liveness' => 'n/a', 'WeeklyInstCount' => []]);

        $this->assertSame(180, $notes->energy);
        $this->assertNull($notes->maxEnergy);
        $this->assertNull($notes->getEnergyFullAt());
        $this->assertNull($notes->liveness);
        $this->assertNull($notes->livenessUnlocked);
        $this->assertNull($notes->weeklyChallengesLeft);
    }

    public function testStaminaNotFullHasTheFullInstantOfKuro(): void
    {
        $service = $this->createService();
        $this->answers = [self::role()];

        $stamina = $service->getStaminaData(self::account());

        $this->assertSame(120, $stamina->getCurrentStamina());
        $this->assertSame(240, $stamina->getMaxStamina());
        $this->assertFalse($stamina->isFull());
        $this->assertSame(intdiv(self::FULL_AT_MS, 1000), $stamina->getFullAt()?->getTimestamp());
        // 120 Waveplates at one every 6 minutes, less the 77 seconds since the last one
        $this->assertSame(120 * 360 - 77, $stamina->getStaminaRecoveryTime());
        $this->assertSame(120 * 360 - 77, $stamina->getSecondsUntilFull($this->clock->now()));
        $this->assertSame([['OAUTH', '600000001', 'Europe']], $this->queries);
    }

    public function testStaminaFullHasNoRecoveryTime(): void
    {
        $service = $this->createService();
        $this->answers = [self::role(['Energy' => 240, 'EnergyRecoverTime' => 0])];

        $stamina = $service->getStaminaData(self::account());

        $this->assertTrue($stamina->isFull());
        $this->assertNull($stamina->getFullAt());
        $this->assertSame(0, $stamina->getStaminaRecoveryTime());
        $this->assertTrue($stamina->reachesThreshold(-1));
    }

    public function testStaminaWithoutMaxFallsBackToTheCap(): void
    {
        $service = $this->createService();
        $this->answers = [['Base' => ['Energy' => 100]]];

        $stamina = $service->getStaminaData(self::account());

        $this->assertSame(240, $stamina->getMaxStamina());
        $this->assertNull($stamina->getStaminaRecoveryTime());
        $this->assertNull($stamina->getFullAt());
    }

    public function testDailiesAreTheDailyActivity(): void
    {
        $service = $this->createService();
        $this->answers = [self::role()];
        $account = self::account();

        $dailies = $service->getDailiesData($account);
        $this->assertCount(1, $dailies);
        $this->assertSame('Daily Activity', $dailies->first()->getName());
        $this->assertSame('60/100', $dailies->first()->getFormattedOutput());
        $this->assertFalse($dailies->allDone());

        $this->answers = [self::role(['Liveness' => 100])];
        $this->assertTrue($service->getDailiesData(self::account(10))->allDone());
    }

    public function testWeekliesCountTheChallengesLeft(): void
    {
        $service = $this->createService();
        $this->answers = [self::role(), self::role(['WeeklyInstCount' => 1]), self::role(['WeeklyInstCount' => 0]), self::role(['WeeklyInstCount' => 5])];

        // 3 left = none done
        $weeklies = $service->getWeekliesData(self::account(1));
        $this->assertSame('Weekly Challenges', $weeklies->first()->getName());
        $this->assertSame('0/3', $weeklies->first()->getFormattedOutput());
        $this->assertFalse($weeklies->allDone());
        $this->assertEquals(new \DateTimeImmutable('2026-11-30 04:00:00 +01:00'), $weeklies->getResetsAt());

        $weeklies = $service->getWeekliesData(self::account(2));
        $this->assertSame('2/3', $weeklies->first()->getFormattedOutput());
        $this->assertFalse($weeklies->allDone());

        $weeklies = $service->getWeekliesData(self::account(3));
        $this->assertSame('3/3', $weeklies->first()->getFormattedOutput());
        $this->assertTrue($weeklies->allDone());

        // More left than the (unverified) maximum: still pending, never a negative count
        $weeklies = $service->getWeekliesData(self::account(4));
        $this->assertSame('0/3', $weeklies->first()->getFormattedOutput());
        $this->assertFalse($weeklies->allDone());
    }

    public function testUnknownDailiesAndWeekliesAreNeverReminded(): void
    {
        $service = $this->createService();
        $this->answers = [['Base' => ['Energy' => 100, 'MaxEnergy' => 240]]];
        $account = self::account();

        $this->assertTrue($service->getDailiesData($account)->allDone());
        $this->assertTrue($service->getWeekliesData($account)->allDone());
    }

    public function testDataGettersShareOneReadPerProfile(): void
    {
        $service = $this->createService();
        $this->answers = [self::role(), self::role(['Energy' => 10])];

        $service->getStaminaData(self::account(9));
        $service->getDailiesData(self::account(9));
        $service->getWeekliesData(self::account(9));
        $this->assertCount(1, $this->queries);

        // Another profile has its own entry
        $this->assertSame(10, $service->getStaminaData(self::account(10))->getCurrentStamina());
        $this->assertCount(2, $this->queries);
    }

    public function testFreshReadReplacesTheCachedEntryAndKeepsItsFetchTime(): void
    {
        $service = $this->createService();
        $this->answers = [self::role(), self::role(['Energy' => 130])];
        $account = self::account();

        $first = $service->getNotes($account);
        $this->assertSame('2026-11-28 17:14:00', $first->getFetchedAt()?->format('Y-m-d H:i:s'));

        $this->clock->sleep(120);
        $this->assertSame(120, $service->getNotes($account)->energy);
        $this->assertSame('2026-11-28 17:14:00', $service->getNotes($account)->getFetchedAt()?->format('Y-m-d H:i:s'));

        $fresh = $service->getNotes($account, true);
        $this->assertSame(130, $fresh->energy);
        $this->assertSame('2026-11-28 17:16:00', $fresh->getFetchedAt()?->format('Y-m-d H:i:s'));
        $this->assertSame(130, $service->getNotes($account)->energy);
        $this->assertCount(2, $this->queries);
    }

    public function testErrorsAreNotCached(): void
    {
        $service = $this->createService();
        $this->answers = [new KurogamesUnavailableException(), ['BattlePass' => []], self::role()];
        $account = self::account();

        try {
            $service->getNotes($account);
            $this->fail('An outage must be thrown.');
        } catch (KurogamesUnavailableException) {
        }

        // A payload without the Base block is an error too
        try {
            $service->getNotes($account);
            $this->fail('A payload without role data must be thrown.');
        } catch (KurogamesException $e) {
            $this->assertNotInstanceOf(KurogamesUnavailableException::class, $e);
        }

        $this->assertSame(120, $service->getNotes($account)->energy);
        $this->assertCount(3, $this->queries);
    }

    public function testUnsavedProfileIsNeverCached(): void
    {
        $service = $this->createService();
        $this->answers = [self::role(), self::role()];

        $service->getNotes(self::account(null));
        $service->getNotes(self::account(null));
        $this->assertCount(2, $this->queries);
    }

    public function testProfileWithoutRegionIsRefusedBeforeAnyCall(): void
    {
        $service = $this->createService();

        $this->expectException(KurogamesException::class);
        try {
            $service->getNotes(self::account(9, null));
        } finally {
            $this->assertSame([], $this->queries);
        }
    }
}
