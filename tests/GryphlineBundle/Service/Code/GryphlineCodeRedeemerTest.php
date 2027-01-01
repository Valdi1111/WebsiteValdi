<?php

namespace App\Tests\GryphlineBundle\Service\Code;

use App\GamesBundle\Service\Code\RedeemedCodes;
use App\GryphlineBundle\Entity\GryphlineAccount;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Exception\SkportAuthException;
use App\GryphlineBundle\Exception\SkportUnavailableException;
use App\GryphlineBundle\Model\Code\GiftCodeAnswer;
use App\GryphlineBundle\Service\ArknightsEndfieldService;
use App\GryphlineBundle\Service\Code\GryphlineCodeRedeemer;
use App\GryphlineBundle\Service\SkportAuthService;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\Tests\GamesBundle\Fixtures\InMemoryRedeemedCodeRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

class GryphlineCodeRedeemerTest extends TestCase
{
    private InMemoryRedeemedCodeRepository $redeemedCodes;

    protected function setUp(): void
    {
        $this->redeemedCodes = new InMemoryRedeemedCodeRepository();
    }

    private function createRedeemer(GiftCodeAnswer|\Throwable|null $answer = null, ?\Throwable $loginError = null): GryphlineCodeRedeemer
    {
        $game = $this->createStub(ArknightsEndfieldService::class);
        $answer instanceof \Throwable ? $game->method('redeemCode')->willThrowException($answer) : $game->method('redeemCode')->willReturn($answer ?? new GiftCodeAnswer(0));
        $auth = $this->createStub(SkportAuthService::class);
        $loginError !== null ? $auth->method('getEndfieldU8Token')->willThrowException($loginError) : $auth->method('getEndfieldU8Token')->willReturn('u8-token');

        return new GryphlineCodeRedeemer(new ServiceLocator(['endfield' => static fn (): ArknightsEndfieldService => $game]), $auth, new RedeemedCodes([$this->redeemedCodes], new MockClock()));
    }

    private static function profile(): GryphlineGameProfile
    {
        $profile = new GryphlineGameProfile()->setAccount(new GryphlineAccount())->setGameUid('4000000001')->setServerId('3');
        new \ReflectionProperty(GryphlineGameProfile::class, 'id')->setValue($profile, 7);

        return $profile;
    }

    public function testOnlyTheEndfieldProfilesAreSupported(): void
    {
        $redeemer = $this->createRedeemer();

        $this->assertTrue($redeemer->supports(self::profile()));
        $this->assertFalse($redeemer->supports(self::profile()->setGameBiz('another')));
        $this->assertFalse($redeemer->supports(new HoyoverseGameProfile()));
    }

    /**
     * @return iterable<string, array{GiftCodeAnswer|\Throwable, ?\Throwable, bool, string}>
     */
    public static function answers(): iterable
    {
        yield 'redeemed' => [new GiftCodeAnswer(0), null, true, 'Code redeemed: the rewards arrive in the in-game mail.'];
        yield 'already used' => [new GiftCodeAnswer(11005, 'The code has already been used by you.'), null, false, 'The code has already been used by you.'];
        yield 'unknown code without a message' => [new GiftCodeAnswer(99999), null, false, 'Gryphline refused the code (99999).'];
        yield 'no answer' => [new SkportUnavailableException(), null, false, 'Gryphline could not be reached. Please try again later.'];
        yield 'error of the other calls of the login' => [new GiftCodeAnswer(0), new SkportAuthException('Endfield binding list request failed: empty list'), false, 'Gryphline could not be reached. Please try again later.'];
    }

    #[DataProvider('answers')]
    public function testTheAnswerIsAMessageForTheUser(GiftCodeAnswer|\Throwable $answer, ?\Throwable $loginError, bool $redeemed, string $message): void
    {
        $result = $this->createRedeemer($answer, $loginError)->redeem(self::profile(), 'CODE');

        $this->assertSame($redeemed, $result->redeemed);
        $this->assertSame($message, $result->message);
        // The automatic task still has to try a refused code
        $this->assertSame($redeemed ? ['CODE' => 'redeemed'] : [], $this->redeemedCodes->outcomes(7));
    }

    public function testALostLoginAsksToLogInAgain(): void
    {
        $profile = self::profile();
        $profile->getAccount()->setTokenRefreshFailed(true);

        $result = $this->createRedeemer(null, new SkportAuthException('Endfield OAuth grant failed: no token'))->redeem($profile, 'CODE');

        $this->assertFalse($result->redeemed);
        $this->assertSame('Gryphline refused the login of this account: log in again on the site.', $result->message);
        $this->assertSame([], $this->redeemedCodes->codes);
    }
}
