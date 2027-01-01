<?php

namespace App\Tests\GamesBundle\Service\Code;

use App\GamesBundle\Model\Code\CodeOutcome;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Model\Code\RedeemedCodeRepositoryInterface;
use App\GamesBundle\Service\Code\RedeemedCodes;
use App\Tests\GamesBundle\Fixtures\InMemoryRedeemedCodeRepository;
use App\Tests\GamesBundle\Status\Fixtures\FakeGameProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * What the site remembers of the codes of a profile, and which ones it still has to redeem.
 */
class RedeemedCodesTest extends TestCase
{
    private InMemoryRedeemedCodeRepository $repository;

    private MockClock $clock;

    private RedeemedCodes $redeemedCodes;

    private FakeGameProfile $profile;

    protected function setUp(): void
    {
        $this->repository = new InMemoryRedeemedCodeRepository();
        $this->clock = new MockClock('2027-01-01 12:00:00', 'UTC');
        $this->redeemedCodes = new RedeemedCodes([$this->repository], $this->clock);
        $this->profile = new FakeGameProfile(5);
    }

    /**
     * @return iterable<string, array{CodeOutcome, bool}>
     */
    public static function outcomes(): iterable
    {
        foreach (CodeOutcome::cases() as $outcome) {
            yield $outcome->value => [$outcome, $outcome === CodeOutcome::NotYet];
        }
    }

    #[DataProvider('outcomes')]
    public function testTheSiteStillRedeemsACodeThatItHasNotTriedOrThatIsNotYetRedeemed(CodeOutcome $outcome, bool $isOpen): void
    {
        $saved = new RedeemCode('SAVED');
        $new = new RedeemCode('NEW');
        $this->redeemedCodes->record($this->profile, $saved, $outcome);

        $this->assertSame($isOpen ? [$saved, $new] : [$new], $this->redeemedCodes->findOpen($this->profile, [$saved, $new]));
        // Another profile of the same player has to redeem it too
        $this->assertSame([$saved, $new], $this->redeemedCodes->findOpen(new FakeGameProfile(6), [$saved, $new]));
    }

    public function testAConfirmedCodeIsNotSentByTheSite(): void
    {
        $codes = [new RedeemCode('NEVER_TRIED'), new RedeemCode('NOT_YET'), new RedeemCode('OPEN')];
        $this->redeemedCodes->record($this->profile, $codes[1], CodeOutcome::NotYet);
        $this->redeemedCodes->confirm($this->profile, $codes[0]);
        $this->redeemedCodes->confirm($this->profile, $codes[1]);

        $this->assertSame([$codes[2]], $this->redeemedCodes->findOpen($this->profile, $codes));
    }

    public function testACodeMadeOfDigitsIsFound(): void
    {
        $code = new RedeemCode('12345678');
        $this->redeemedCodes->record($this->profile, $code, CodeOutcome::Redeemed, 0);

        $this->assertSame([], $this->redeemedCodes->findOpen($this->profile, [$code]));
    }

    public function testTheAnswerIsSavedOverTheOneOfACodeNotYetRedeemed(): void
    {
        $this->redeemedCodes->record($this->profile, new RedeemCode('A', ['Crystal x30']), CodeOutcome::NotYet, -1071);
        $this->clock->sleep(86400);

        // As /redeem does, which does not know the rewards
        $this->redeemedCodes->record($this->profile, new RedeemCode('A'), CodeOutcome::Redeemed, 0);

        $this->assertSame(['A' => 'redeemed'], $this->repository->outcomes(5));
        $code = $this->redeemedCodes->of($this->profile)['A'];
        $this->assertSame(0, $code->getAnswerCode());
        $this->assertSame(['Crystal x30'], $code->getRewards());
        $this->assertSame('2027-01-02', $code->getProcessedAt()?->format('Y-m-d'));
        $this->assertNull($code->getConfirmedAt());
    }

    public function testAnAttemptWithoutAnAnswerKeepsTheAnswerBefore(): void
    {
        $this->redeemedCodes->record($this->profile, new RedeemCode('A'), CodeOutcome::NotYet, -1071);
        $this->redeemedCodes->record($this->profile, new RedeemCode('A'), CodeOutcome::NotYet);

        $this->assertSame(-1071, $this->redeemedCodes->of($this->profile)['A']->getAnswerCode());
    }

    public function testASecondAttemptDoesNotHideARedemption(): void
    {
        $this->redeemedCodes->record($this->profile, new RedeemCode('A'), CodeOutcome::Redeemed, 0);
        $this->redeemedCodes->record($this->profile, new RedeemCode('A'), CodeOutcome::AlreadyUsed, -2017);

        $this->assertSame(CodeOutcome::Redeemed, $this->redeemedCodes->of($this->profile)['A']->getOutcome());
        $this->assertSame(0, $this->redeemedCodes->of($this->profile)['A']->getAnswerCode());
    }

    public function testACodeInAnotherCaseIsTheSame(): void
    {
        $this->redeemedCodes->record($this->profile, new RedeemCode('Winter'), CodeOutcome::Redeemed, 0);

        $this->assertSame([], $this->redeemedCodes->findOpen($this->profile, [new RedeemCode('WINTER')]));
    }

    public function testConfirmKeepsTheAnswerOfThePublisher(): void
    {
        $this->redeemedCodes->record($this->profile, new RedeemCode('A'), CodeOutcome::ByHand, 12003);
        $this->clock->sleep(86400);

        $this->redeemedCodes->confirm($this->profile, new RedeemCode('A', ['Oroberyl x150']));

        $code = $this->redeemedCodes->of($this->profile)['A'];
        $this->assertSame(CodeOutcome::ByHand, $code->getOutcome());
        $this->assertSame(12003, $code->getAnswerCode());
        $this->assertSame(['Oroberyl x150'], $code->getRewards());
        $this->assertSame('2027-01-01', $code->getProcessedAt()?->format('Y-m-d'));
        $this->assertSame('2027-01-02', $code->getConfirmedAt()?->format('Y-m-d'));
        $this->assertFalse($code->isLeftToPlayer());
    }

    public function testUndoRemovesARowThatOnlyHeldTheConfirmation(): void
    {
        $this->redeemedCodes->confirm($this->profile, new RedeemCode('A'));
        $this->assertSame(['A' => null], $this->repository->outcomes(5));

        $this->redeemedCodes->undoConfirmation($this->profile, 'A');

        $this->assertSame([], $this->repository->codes[5]);
    }

    public function testUndoKeepsTheAnswerOfThePublisher(): void
    {
        $this->redeemedCodes->record($this->profile, new RedeemCode('A'), CodeOutcome::NotYet, -1071);
        $this->redeemedCodes->confirm($this->profile, new RedeemCode('A'));

        $this->redeemedCodes->undoConfirmation($this->profile, 'A');

        $this->assertSame(['A' => 'not_yet'], $this->repository->outcomes(5));
        $code = $this->redeemedCodes->of($this->profile)['A'];
        $this->assertNull($code->getConfirmedAt());
        $this->assertSame(-1071, $code->getAnswerCode());
        $this->assertTrue($code->isLeftToPlayer());
    }

    public function testUndoOfACodeWithoutConfirmationChangesNothing(): void
    {
        $this->redeemedCodes->record($this->profile, new RedeemCode('A'), CodeOutcome::Redeemed, 0);

        $this->redeemedCodes->undoConfirmation($this->profile, 'A');
        $this->redeemedCodes->undoConfirmation($this->profile, 'UNKNOWN');

        $this->assertSame(['A' => 'redeemed'], $this->repository->outcomes(5));
    }

    public function testEachProviderHasItsTable(): void
    {
        $other = $this->createMock(RedeemedCodeRepositoryInterface::class);
        $other->expects($this->once())->method('supports')->with($this->profile)->willReturn(false);
        $other->expects($this->never())->method('save');

        new RedeemedCodes([$other, $this->repository], $this->clock)->record($this->profile, new RedeemCode('A'), CodeOutcome::Redeemed);

        $this->assertSame(['A' => 'redeemed'], $this->repository->outcomes(5));
    }

    public function testAProfileWithoutATableIsAnError(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RedeemedCodes([], $this->clock)->of($this->profile);
    }
}
