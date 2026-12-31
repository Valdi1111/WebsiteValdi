<?php

namespace App\Tests\HoyoverseBundle\Service\Code;

use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Exception\CodeRedeemFailedException;
use App\HoyoverseBundle\Model\Game\HasAutoCodeRedemptionInterface;
use App\HoyoverseBundle\Model\ParsedCookie;
use App\HoyoverseBundle\Model\RedeemableCode;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use App\HoyoverseBundle\Service\Code\CodeRedeemThrottle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * At least 6 seconds between two redemptions of the same game, whatever the result of the first one.
 */
class CodeRedeemThrottleTest extends TestCase
{
    private MockClock $clock;
    private LockFactory $locks;
    private CodeRedeemThrottle $throttle;

    /** @var list<int> seconds since the start of the test, one per redemption */
    private array $redeemedAt = [];
    /** Whether the lock of game 2 was taken during each redemption */
    private array $locked = [];
    private ?\Throwable $error = null;

    protected function setUp(): void
    {
        $this->clock = new MockClock('@1000');
        $this->locks = new LockFactory(new InMemoryStore());
        $this->throttle = new CodeRedeemThrottle(new ArrayAdapter(), $this->locks, $this->clock);
    }

    private function redeem(int $gameId = 2): void
    {
        $gameService = $this->createStub(HasAutoCodeRedemptionInterface::class);
        $gameService->method('redeemCode')->willReturnCallback(function (): void {
            $this->redeemedAt[] = $this->clock->now()->getTimestamp() - 1000;
            $this->locked[] = !$this->locks->createLock('hoyoverse_redeem_2')->acquire();
            if ($this->error !== null) {
                throw $this->error;
            }
        });

        $this->throttle->redeem(
            $gameService,
            new RuntimeAccountData()->setParsedCookie(new ParsedCookie())->setGameProfile(new HoyoverseGameProfile()->setGameId($gameId)),
            new RedeemableCode()->setCode('GENSHINGIFT'),
        );
    }

    public function testTwoRedemptionsOfAGameAreSixSecondsApart(): void
    {
        $this->redeem();
        $this->clock->sleep(2);
        $this->redeem();
        // Long enough after the last one: no wait
        $this->clock->sleep(10);
        $this->redeem();

        $this->assertSame([0, 6, 16], $this->redeemedAt);
    }

    public function testAnotherGameDoesNotWait(): void
    {
        $this->redeem(2);
        $this->redeem(6);

        $this->assertSame([0, 0], $this->redeemedAt);
    }

    public function testTheLockIsHeldDuringTheRedemptionAndReleasedAlsoAfterAnError(): void
    {
        $this->error = new CodeRedeemFailedException('refused');
        try {
            $this->redeem();
            $this->fail('The error of the game service must go on.');
        } catch (CodeRedeemFailedException) {
        }
        $this->assertSame([true], $this->locked);
        $this->assertTrue($this->locks->createLock('hoyoverse_redeem_2')->acquire());

        // A refused code counts for the interval too
        $this->error = null;
        $this->redeem();
        $this->assertSame([0, 6], $this->redeemedAt);
    }
}
