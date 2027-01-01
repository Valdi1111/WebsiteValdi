<?php

namespace App\Tests\HoyoverseBundle\Service\Code;

use App\GamesBundle\Model\Code\CodeOutcome;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Service\Code\RedeemedCodes;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Exception\CodeRedeemFailedException;
use App\HoyoverseBundle\Model\ParsedCookie;
use App\HoyoverseBundle\Model\RedeemableCode;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use App\HoyoverseBundle\Service\Code\CodeRedeemThrottle;
use App\HoyoverseBundle\Service\Code\HoyoverseCodeRedeemer;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\HonkaiImpact3rdService;
use App\Tests\GamesBundle\Fixtures\InMemoryRedeemedCodeRepository;
use App\Tests\HoyoverseBundle\CookieUtilsStubTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

class HoyoverseCodeRedeemerTest extends TestCase
{
    use CookieUtilsStubTrait;

    private const int PROFILE_ID = 7;

    /** @var list<string> codes sent to HoYoverse */
    private array $sent = [];
    private InMemoryRedeemedCodeRepository $repository;
    private RedeemedCodes $redeemedCodes;

    protected function setUp(): void
    {
        $this->repository = new InMemoryRedeemedCodeRepository();
        $this->redeemedCodes = new RedeemedCodes([$this->repository], new MockClock());
    }

    private function createRedeemer(?CodeRedeemFailedException $error = null, bool $withTokens = true): HoyoverseCodeRedeemer
    {
        // Real game service, with the API call replaced
        $genshin = new class(new NullLogger()) extends GenshinImpactService {
            public ?\Closure $onRedeem = null;

            public function redeemCode(RuntimeAccountData $account, RedeemableCode $redeemableCode): void
            {
                ($this->onRedeem)($redeemableCode);
            }
        };
        $genshin->onRedeem = function (RedeemableCode $code) use ($error): void {
            $this->sent[] = (string) $code->getCode();
            if ($error !== null) {
                throw $error;
            }
        };

        $cookie = new ParsedCookie()->setLtokenV2('token')->setLtuidV2('1')->setLtmidV2('mid');
        if ($withTokens) {
            $cookie->setCookieTokenV2('cookie-token')->setAccountMidV2('mid')->setAccountIdV2('1');
        }

        return new HoyoverseCodeRedeemer(
            new ServiceLocator([
                GenshinImpactService::GAME_ID => static fn (): GenshinImpactService => $genshin,
                HonkaiImpact3rdService::GAME_ID => static fn (): HonkaiImpact3rdService => new HonkaiImpact3rdService(new NullLogger()),
            ]),
            $this->parsingCookieUtils($cookie),
            new CodeRedeemThrottle(new ArrayAdapter(), new LockFactory(new InMemoryStore()), new MockClock()),
            $this->redeemedCodes,
        );
    }

    private static function profile(int $gameId = GenshinImpactService::GAME_ID): HoyoverseGameProfile
    {
        $profile = new HoyoverseGameProfile()->setAccount(new HoyoverseAccount()->setCookie('cookie'))->setGameId($gameId);
        new \ReflectionProperty(HoyoverseGameProfile::class, 'id')->setValue($profile, self::PROFILE_ID);

        return $profile;
    }

    public function testOnlyTheGamesWithAWebRedemptionAreSupported(): void
    {
        $redeemer = $this->createRedeemer();

        $this->assertTrue($redeemer->supports(self::profile()));
        $this->assertFalse($redeemer->supports(self::profile(HonkaiImpact3rdService::GAME_ID)));
        $this->assertFalse($redeemer->supports(self::profile(999)));
    }

    public function testRedeemedCode(): void
    {
        $result = $this->createRedeemer()->redeem(self::profile(), 'GENSHINGIFT');

        $this->assertTrue($result->redeemed);
        $this->assertSame(['GENSHINGIFT'], $this->sent);
        $this->assertSame(['GENSHINGIFT' => CodeOutcome::Redeemed->value], $this->repository->outcomes(self::PROFILE_ID));
        $this->assertSame(0, $this->repository->codes[self::PROFILE_ID][0]->getAnswerCode());
    }

    public function testACodeLeftToThePlayerCanBeRedeemed(): void
    {
        $this->redeemedCodes->record(self::profile(), new RedeemCode('GENSHINGIFT', ['Primogem x60']), CodeOutcome::ByHand, -2011);

        $this->createRedeemer()->redeem(self::profile(), 'GENSHINGIFT');

        $this->assertSame(['GENSHINGIFT'], $this->sent);
        $this->assertSame(['GENSHINGIFT' => CodeOutcome::Redeemed->value], $this->repository->outcomes(self::PROFILE_ID));
        $this->assertSame(['Primogem x60'], $this->repository->codes[self::PROFILE_ID][0]->getRewards());
    }

    public function testARefusedCodeDoesNotChangeWhatTheAutomaticTaskSaved(): void
    {
        $this->redeemedCodes->record(self::profile(), new RedeemCode('GENSHINGIFT'), CodeOutcome::NotYet, -1071);

        $this->createRedeemer(new CodeRedeemFailedException('refused')->setHoyolabRetcode(-2003))->redeem(self::profile(), 'GENSHINGIFT');

        $this->assertSame(['GENSHINGIFT'], $this->sent);
        $this->assertSame(['GENSHINGIFT' => CodeOutcome::NotYet->value], $this->repository->outcomes(self::PROFILE_ID));
        $this->assertSame(-1071, $this->repository->codes[self::PROFILE_ID][0]->getAnswerCode());
    }

    /**
     * @return iterable<string, array{?int, ?string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'with the message of HoYoverse' => [-2017, 'Redemption code already in use', 'Redemption code already in use'];
        yield 'without message' => [-2006, '', 'HoYoverse refused the code (-2006).'];
        yield 'maintenance' => [10307, '', 'The game is in maintenance, try again later.'];
        yield 'network error' => [null, null, 'HoYoverse could not be reached, try again later.'];
    }

    #[DataProvider('refusals')]
    public function testRefusedCodeSaysWhy(?int $retcode, ?string $hoyolabMessage, string $expected): void
    {
        $error = new CodeRedeemFailedException('Network exception: https://example.test/?uid=700000001')
            ->setHoyolabRetcode($retcode)
            ->setHoyolabMessage($hoyolabMessage);

        $result = $this->createRedeemer($error)->redeem(self::profile(), 'GENSHINGIFT');

        $this->assertFalse($result->redeemed);
        $this->assertSame($expected, $result->message);
        $this->assertSame([], $this->repository->codes);
    }

    public function testAnAccountWithoutRedemptionTokensGetsTheRedemptionLinkWithoutAnApiCall(): void
    {
        $result = $this->createRedeemer(withTokens: false)->redeem(self::profile(), 'GENSHINGIFT');

        $this->assertFalse($result->redeemed);
        $this->assertStringContainsString('(https://genshin.hoyoverse.com/en/gift?code=GENSHINGIFT)', $result->message);
        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->repository->codes);
    }
}
