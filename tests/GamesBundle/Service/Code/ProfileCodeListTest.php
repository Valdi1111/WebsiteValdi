<?php

namespace App\Tests\GamesBundle\Service\Code;

use App\CoreBundle\Service\UserRoleResolver;
use App\GamesBundle\Model\Code\CodeOutcome;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Model\Game\HasCodeRedemptionInterface;
use App\GamesBundle\Model\Profile\ProfileSetting;
use App\GamesBundle\Model\Profile\ProfileSettingKind;
use App\GamesBundle\Service\Code\GameCodes;
use App\GamesBundle\Service\Code\ProfileCodeList;
use App\GamesBundle\Service\Code\RedeemedCodes;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\Tests\GamesBundle\Fixtures\FakeCodeGame;
use App\Tests\GamesBundle\Fixtures\InMemoryGameCodeRepository;
use App\Tests\GamesBundle\Fixtures\InMemoryRedeemedCodeRepository;
use App\Tests\GamesBundle\Status\Fixtures\FakeGameProfile;
use App\Tests\GamesBundle\Status\Fixtures\FakeProfileProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\PropertyAccess\PropertyAccess;

/**
 * Which codes the page of a profile asks the player to redeem, and what it says about the others.
 */
class ProfileCodeListTest extends TestCase
{
    private InMemoryGameCodeRepository $gameCodeRepository;

    private InMemoryRedeemedCodeRepository $redeemedCodeRepository;

    private MockClock $clock;

    private GameCodes $gameCodes;

    private RedeemedCodes $redeemedCodes;

    private FakeProfileProvider $provider;

    private ProfileCodeList $list;

    private FakeGameProfile $profile;

    protected function setUp(): void
    {
        $this->gameCodeRepository = new InMemoryGameCodeRepository();
        $this->redeemedCodeRepository = new InMemoryRedeemedCodeRepository();
        $this->clock = new MockClock('2027-01-01 12:00:00', 'UTC');
        $this->gameCodes = new GameCodes($this->gameCodeRepository, $this->clock);
        $this->redeemedCodes = new RedeemedCodes([$this->redeemedCodeRepository], $this->clock);
        $this->provider = new FakeProfileProvider();
        $this->provider->services = ['fake_game' => new FakeCodeGame()];
        $this->list = new ProfileCodeList(
            new GameProfileRegistry([$this->provider], $this->createStub(UserRoleResolver::class), ['fake' => 'ROLE_FAKE']),
            $this->gameCodeRepository,
            $this->redeemedCodes,
            PropertyAccess::createPropertyAccessor(),
            $this->clock,
        );
        $this->profile = new FakeGameProfile(5);
    }

    private function useGameRedeemedByTheSite(): void
    {
        $this->provider->services = ['fake_game' => new class extends FakeCodeGame implements HasCodeRedemptionInterface {
        }];
        $this->provider->settings = [new ProfileSetting('code_redeem', 'Code redemption', ProfileSettingKind::Automation, HasCodeRedemptionInterface::class, 'codeRedeem')];
    }

    /**
     * The codes that the source lists now.
     */
    private function setActive(string ...$codes): void
    {
        $this->gameCodes->update('fg', array_map(self::code(...), $codes));
    }

    private static function code(string $code): RedeemCode
    {
        return new RedeemCode($code, ['Crystal x30']);
    }

    /**
     * @return array{to_redeem: list<string>, older: list<string>, history: array<string, string>} the codes, and the
     *                                                                                           outcome of the history
     */
    private function read(): array
    {
        $list = $this->list->of($this->profile);

        return [
            'to_redeem' => array_column($list['to_redeem'], 'code'),
            'older' => array_column($list['older'], 'code'),
            'history' => array_column($list['history'], 'outcome', 'code'),
        ];
    }

    public function testEveryActiveCodeOfAGameRedeemedInGameIsToRedeem(): void
    {
        $this->setActive('A', 'GONE');
        $this->setActive('A', 'B');

        $this->assertSame([
            'instructions' => FakeCodeGame::INSTRUCTIONS,
            'to_redeem' => [
                ['code' => 'A', 'rewards' => ['Crystal x30'], 'seen_at' => '2027-01-01T12:00:00+00:00'],
                ['code' => 'B', 'rewards' => ['Crystal x30'], 'seen_at' => '2027-01-01T12:00:00+00:00'],
            ],
            'older' => [],
            'history' => [],
        ], $this->list->of($this->profile));
    }

    public function testACodeMarkedAsRedeemedGoesToTheHistoryUntilTheMarkIsUndone(): void
    {
        $this->setActive('A', 'B');
        $this->clock->sleep(3600);

        $this->assertTrue($this->list->confirm($this->profile, 'a'));

        $list = $this->list->of($this->profile);
        $this->assertSame(['B'], array_column($list['to_redeem'], 'code'));
        $this->assertSame([
            ['code' => 'A', 'rewards' => ['Crystal x30'], 'outcome' => 'confirmed', 'answer_code' => null, 'date' => '2027-01-01T13:00:00+00:00', 'can_undo' => true],
        ], $list['history']);

        // The other profiles still have to redeem it
        $this->assertSame(['A', 'B'], array_column($this->list->of(new FakeGameProfile(6))['to_redeem'], 'code'));

        $this->list->undoConfirmation($this->profile, 'a');
        $this->assertSame(['to_redeem' => ['A', 'B'], 'older' => [], 'history' => []], $this->read());
    }

    public function testACodeMarkedAsRedeemedStaysInTheHistoryWhenItLeavesTheList(): void
    {
        $this->setActive('A', 'B');
        $this->list->confirm($this->profile, 'A');

        $this->setActive('B');

        $this->assertSame(['to_redeem' => ['B'], 'older' => [], 'history' => ['A' => 'confirmed']], $this->read());
    }

    /**
     * @return iterable<string, array{CodeOutcome, bool}>
     */
    public static function outcomes(): iterable
    {
        yield 'redeemed' => [CodeOutcome::Redeemed, false];
        yield 'already used' => [CodeOutcome::AlreadyUsed, false];
        yield 'refused' => [CodeOutcome::Refused, false];
        yield 'by hand' => [CodeOutcome::ByHand, true];
        yield 'not yet' => [CodeOutcome::NotYet, true];
        yield 'uncertain' => [CodeOutcome::Uncertain, false];
    }

    #[DataProvider('outcomes')]
    public function testTheSiteLeavesToThePlayerOnlyWhatItCannotRedeem(CodeOutcome $outcome, bool $isToRedeem): void
    {
        $this->useGameRedeemedByTheSite();
        $this->setActive('A', 'NOT_TRIED');
        $this->redeemedCodes->record($this->profile, self::code('A'), $outcome, -1);

        $list = $this->list->of($this->profile);

        // The instructions are for an account that cannot redeem: the page does not show them for every code
        $this->assertNull($list['instructions']);
        $this->assertSame($isToRedeem ? ['A'] : [], array_column($list['to_redeem'], 'code'));
        $this->assertSame($isToRedeem ? [] : [
            ['code' => 'A', 'rewards' => ['Crystal x30'], 'outcome' => $outcome->value, 'answer_code' => -1, 'date' => '2027-01-01T12:00:00+00:00', 'can_undo' => false],
        ], $list['history']);
    }

    public function testACodeLeftToThePlayerCanBeMarkedAsRedeemed(): void
    {
        $this->useGameRedeemedByTheSite();
        $this->setActive('A');
        $this->redeemedCodes->record($this->profile, self::code('A'), CodeOutcome::ByHand, 12003);

        $this->list->confirm($this->profile, 'A');
        $this->assertSame(['to_redeem' => [], 'older' => [], 'history' => ['A' => 'confirmed']], $this->read());

        $this->list->undoConfirmation($this->profile, 'A');
        $this->assertSame(['to_redeem' => ['A'], 'older' => [], 'history' => []], $this->read());
    }

    public function testACodeLeftToThePlayerThatLeavesTheListIsMissed(): void
    {
        $this->useGameRedeemedByTheSite();
        $this->setActive('BY_HAND', 'NOT_YET', 'CONFIRMED', 'STILL_THERE');
        foreach (['BY_HAND' => CodeOutcome::ByHand, 'NOT_YET' => CodeOutcome::NotYet, 'CONFIRMED' => CodeOutcome::ByHand] as $code => $outcome) {
            $this->redeemedCodes->record($this->profile, self::code($code), $outcome);
        }
        $this->list->confirm($this->profile, 'CONFIRMED');

        $this->setActive('STILL_THERE');
        $this->assertSame(['to_redeem' => [], 'older' => [], 'history' => ['BY_HAND' => 'missed', 'NOT_YET' => 'missed', 'CONFIRMED' => 'confirmed']], $this->read());

        // The source lists it again
        $this->setActive('STILL_THERE', 'BY_HAND');
        $this->assertSame(['to_redeem' => ['BY_HAND'], 'older' => [], 'history' => ['NOT_YET' => 'missed', 'CONFIRMED' => 'confirmed']], $this->read());
    }

    public function testACodeIsOlderAfterSixtyDays(): void
    {
        $this->setActive('A');
        $this->clock->modify('+1 day');
        $this->setActive('A', 'B');

        $this->clock->modify('+59 days');
        $this->assertEqualsCanonicalizing(['A', 'B'], $this->read()['to_redeem']);
        $this->assertSame([], $this->read()['older']);

        $this->clock->modify('+1 second');
        $this->assertSame(['to_redeem' => ['B'], 'older' => ['A'], 'history' => []], $this->read());

        // An older code can still be marked
        $this->assertTrue($this->list->confirm($this->profile, 'A'));
        $this->assertSame(['to_redeem' => ['B'], 'older' => [], 'history' => ['A' => 'confirmed']], $this->read());
    }

    public function testACodeThatTheSiteLeavesToThePlayerIsOlderTooAfterSixtyDays(): void
    {
        $this->useGameRedeemedByTheSite();
        $this->setActive('A');
        $this->clock->modify('+61 days');
        // The day when the code was left to the player does not matter
        $this->redeemedCodes->record($this->profile, self::code('A'), CodeOutcome::NotYet);

        $this->assertSame(['to_redeem' => [], 'older' => ['A'], 'history' => []], $this->read());
    }

    public function testTheHistoryIsFromTheNewestDate(): void
    {
        $this->useGameRedeemedByTheSite();
        $this->setActive('OLD', 'MARKED', 'NEW');
        $this->redeemedCodes->record($this->profile, self::code('OLD'), CodeOutcome::Redeemed);
        $this->redeemedCodes->record($this->profile, self::code('MARKED'), CodeOutcome::ByHand);
        $this->clock->sleep(60);
        $this->redeemedCodes->record($this->profile, self::code('NEW'), CodeOutcome::Redeemed);
        $this->clock->sleep(60);
        // The date of the mark counts, not the one of the answer
        $this->list->confirm($this->profile, 'MARKED');

        $this->assertSame(['MARKED', 'NEW', 'OLD'], array_column($this->list->of($this->profile)['history'], 'code'));
    }

    public function testACodeTypedByThePlayerHasTheRewardsOfTheSource(): void
    {
        $this->useGameRedeemedByTheSite();
        $this->setActive('A');
        $this->redeemedCodes->record($this->profile, new RedeemCode('A'), CodeOutcome::Redeemed, 0);

        $this->assertSame(['Crystal x30'], $this->list->of($this->profile)['history'][0]['rewards']);
    }

    /**
     * @return iterable<string, array{FakeGameProfile}>
     */
    public static function profilesWithoutTheTask(): iterable
    {
        $settingOff = new FakeGameProfile(5);
        $settingOff->codeRedeem = false;
        yield 'setting off' => [$settingOff];
        yield 'profile not active' => [new FakeGameProfile(5, active: false)];
    }

    #[DataProvider('profilesWithoutTheTask')]
    public function testAPlayerWithoutTheAutomaticRedemptionRedeemsEveryCodeByHand(FakeGameProfile $profile): void
    {
        $this->useGameRedeemedByTheSite();
        $this->setActive('A', 'USED');
        $this->redeemedCodes->record($this->profile, self::code('USED'), CodeOutcome::AlreadyUsed, -2017);
        $this->assertSame([], $this->read()['to_redeem']);

        $this->profile = $profile;

        $this->assertSame(['to_redeem' => ['A'], 'older' => [], 'history' => ['USED' => 'already_used']], $this->read());
    }

    public function testTheMarkOfACodeThatCouldNotBeMarkedAgainStays(): void
    {
        $this->setActive('A');
        $this->list->confirm($this->profile, 'A');
        $this->assertTrue($this->list->of($this->profile)['history'][0]['can_undo']);

        $this->setActive();

        $this->assertFalse($this->list->of($this->profile)['history'][0]['can_undo']);
    }

    public function testACodeTypedByThePlayerKeepsItsRewardsWhenItLeavesTheList(): void
    {
        $this->useGameRedeemedByTheSite();
        $this->setActive('A', '12345678');
        $this->redeemedCodes->record($this->profile, new RedeemCode('12345678'), CodeOutcome::Redeemed, 0);
        $this->setActive('A');

        $this->assertSame(['Crystal x30'], $this->list->of($this->profile)['history'][0]['rewards']);
    }

    public function testOnlyAnActiveCodeCanBeMarked(): void
    {
        $this->setActive('A', 'GONE');
        $this->setActive('A');

        $this->assertFalse($this->list->confirm($this->profile, 'GONE'));
        $this->assertFalse($this->list->confirm($this->profile, 'UNKNOWN'));

        $this->assertSame([], $this->redeemedCodeRepository->codes);
    }

    public function testOnlyTheGamesWithCodesAreSupported(): void
    {
        $this->assertTrue($this->list->supports($this->profile));

        $this->useGameRedeemedByTheSite();
        $this->assertTrue($this->list->supports($this->profile));

        $this->provider->services = ['fake_game' => new \stdClass()];
        $this->assertFalse($this->list->supports($this->profile));
        $this->assertFalse($this->list->supports(new FakeGameProfile(5, 'another_game')));
    }

    public function testTheCodesOfAnotherGameAreNotListed(): void
    {
        $this->setActive('A');
        $this->gameCodes->update('other', [self::code('B')]);

        $this->assertSame(['to_redeem' => ['A'], 'older' => [], 'history' => []], $this->read());
        $this->assertFalse($this->list->confirm($this->profile, 'B'));
    }
}
