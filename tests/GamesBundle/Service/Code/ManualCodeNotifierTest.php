<?php

namespace App\Tests\GamesBundle\Service\Code;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\GamesBundle\Model\Code\CodeOutcome;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Service\Code\GameCodes;
use App\GamesBundle\Service\Code\ManualCodeNotifier;
use App\GamesBundle\Service\Code\RedeemedCodes;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\Tests\GamesBundle\Fixtures\InMemoryGameCodeRepository;
use App\Tests\GamesBundle\Fixtures\InMemoryRedeemedCodeRepository;
use App\Tests\GamesBundle\GamesNotifierTestTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The codes redeemed in game are told once, in one message for every player. An account that cannot redeem on the web gets
 * its own message, once per code.
 */
class ManualCodeNotifierTest extends TestCase
{
    use GamesNotifierTestTrait;

    /** @var list<array{list<string>, UniversalEmbed}> Discord ids of the users, embed */
    private array $sent = [];

    private bool $sendingFails = false;

    /** @var list<string> the choice of the users */
    private array $platforms = ['discord'];

    /** @var list<string> Discord ids of the users without a platform */
    private array $unreachable = [];

    private InMemoryGameCodeRepository $gameCodeRepository;

    private InMemoryRedeemedCodeRepository $redeemedCodeRepository;

    private GameCodes $gameCodes;

    private RedeemedCodes $redeemedCodes;

    private ManualCodeNotifier $notifier;

    protected function setUp(): void
    {
        $clock = new MockClock();
        $this->gameCodeRepository = new InMemoryGameCodeRepository();
        $this->redeemedCodeRepository = new InMemoryRedeemedCodeRepository();
        $this->gameCodes = new GameCodes($this->gameCodeRepository, $clock);
        $this->redeemedCodes = new RedeemedCodes([$this->redeemedCodeRepository], $clock);

        $notifier = $this->gamesNotifier(function (array $recipients, UniversalEmbed $embed): void {
            if ($this->sendingFails) {
                throw new \RuntimeException('Queue not available.');
            }
            $this->sent[] = [array_map(static fn (array $recipient): string => (string) $recipient[0]->getDiscordUserId(), $recipients), $embed];
        }, fn (User $user): array => in_array($user->getDiscordUserId(), $this->unreachable, true) ? [] : $this->platforms);

        $this->notifier = new ManualCodeNotifier($notifier, new GameProfileEmbedFactory($clock), $this->gameCodes, $this->redeemedCodes);
    }

    private static function profile(int $id): HoyoverseGameProfile
    {
        $profile = new HoyoverseGameProfile()
            ->setAccount(new HoyoverseAccount()->setUser(new User()->setDiscordUserId('u' . $id)))
            ->setGameName('Honkai Impact 3rd')
            ->setGameUid('10000000' . $id)
            ->setNickname('Captain' . $id)
            ->setIconUrl('https://example.com/hi3.png');
        new \ReflectionProperty(HoyoverseGameProfile::class, 'id')->setValue($profile, $id);

        return $profile;
    }

    /**
     * @return list<RedeemCode>
     */
    private static function codes(string ...$codes): array
    {
        return array_map(static fn (string $code): RedeemCode => new RedeemCode($code, ['Crystal x30']), $codes);
    }

    /**
     * A run of the task: the source lists these codes.
     *
     * @param list<HoyoverseGameProfile> $profiles
     * @param list<RedeemCode>           $codes
     */
    private function announce(array $profiles, array $codes): int
    {
        return $this->notifier->announce($profiles, $this->gameCodes->update('hi3', $codes), 'Redeem it in game.');
    }

    /**
     * @return list<string> values of the "Code" fields
     */
    private static function codeFields(UniversalEmbed $embed): array
    {
        $fields = array_filter($embed->getFields(), static fn ($field): bool => $field->getName() === 'Code');

        return array_values(array_map(static fn ($field): string => (string) $field->getValue(), $fields));
    }

    public function testEveryNewCodeAndEveryUserInOneMessage(): void
    {
        $profiles = [self::profile(1), self::profile(2), self::profile(3), self::profile(4)];

        $this->assertSame(1, $this->announce($profiles, self::codes('A', 'B', 'C')));

        $this->assertCount(1, $this->sent);
        [$users, $embed] = $this->sent[0];
        $this->assertSame(['u1', 'u2', 'u3', 'u4'], $users);
        $this->assertSame(["`A`\nCrystal x30", "`B`\nCrystal x30", "`C`\nCrystal x30"], self::codeFields($embed));
        $this->assertSame('Honkai Impact 3rd - Code Redeem', $embed->getTitle());
        $this->assertSame("Codes Found - Manual Redemption Required\nRedeem it in game.", $embed->getDescription());

        // Every user reads it: nothing about a player
        $this->assertCount(3, $embed->getFields());
        $this->assertStringNotContainsString('Captain', serialize($embed));
        $this->assertStringNotContainsString('10000000', serialize($embed));

        // The next run has nothing to say
        $this->assertSame(['A', 'B', 'C'], $this->gameCodeRepository->announced());
        $this->assertSame(0, $this->announce($profiles, self::codes('A', 'B', 'C')));
        $this->assertCount(1, $this->sent);

        // The player has not said anything: nothing is saved for the profiles
        $this->assertSame([], $this->redeemedCodeRepository->codes);
    }

    public function testAProfileAddedLaterGetsOnlyTheNewCodeAsTheOthers(): void
    {
        $this->announce([self::profile(1), self::profile(2)], self::codes('A', 'B'));
        $this->sent = [];

        $this->assertSame(0, $this->announce([self::profile(1), self::profile(2), self::profile(3)], self::codes('A', 'B')));
        $this->assertSame([], $this->sent);

        $this->announce([self::profile(1), self::profile(2), self::profile(3)], self::codes('A', 'B', 'NEW'));

        $this->assertCount(1, $this->sent);
        $this->assertSame(['u1', 'u2', 'u3'], $this->sent[0][0]);
        $this->assertSame(["`NEW`\nCrystal x30"], self::codeFields($this->sent[0][1]));
        $this->assertStringStartsWith('Code Found', (string) $this->sent[0][1]->getDescription());
    }

    public function testACodeThatComesBackIsNotToldAgain(): void
    {
        $profiles = [self::profile(1)];
        $this->announce($profiles, self::codes('A', 'B'));
        $this->announce($profiles, self::codes('B'));

        $this->assertSame(0, $this->announce($profiles, self::codes('A', 'B')));

        $this->assertCount(1, $this->sent);
    }

    public function testTheCodesWaitUntilAPlayerCanBeReached(): void
    {
        $this->platforms = [];
        $this->assertSame(0, $this->announce([self::profile(1)], self::codes('A')));
        // Platform chosen, account not linked
        $this->platforms = ['telegram'];
        $this->assertSame(0, $this->announce([self::profile(1)], self::codes('A')));
        $this->assertSame([], $this->gameCodeRepository->announced());
        $this->assertSame(['A'], array_map(static fn ($code): string => $code->getCode(), $this->gameCodeRepository->findActive('hi3')));

        $this->platforms = ['discord'];
        $this->announce([self::profile(1)], self::codes('A'));

        $this->assertSame([['u1']], array_column($this->sent, 0));
        $this->assertSame(['A'], $this->gameCodeRepository->announced());
    }

    public function testAPlayerThatNothingReachesDoesNotHoldTheCodesOfTheOthers(): void
    {
        $this->unreachable = ['u1'];

        $this->assertSame(1, $this->announce([self::profile(1), self::profile(2)], self::codes('A')));

        $this->assertSame([['u2']], array_column($this->sent, 0));
        $this->assertSame(['A'], $this->gameCodeRepository->announced());
    }

    public function testAFailedSendRemembersNothing(): void
    {
        $this->sendingFails = true;
        try {
            $this->announce([self::profile(1)], self::codes('A'));
            $this->fail('The error must reach the handler.');
        } catch (\RuntimeException) {
        }
        $this->assertSame([], $this->gameCodeRepository->announced());

        $this->sendingFails = false;
        $this->announce([self::profile(1)], self::codes('A'));
        $this->assertCount(1, $this->sent);
    }

    public function testTwentyCodesPerMessage(): void
    {
        $this->assertSame(2, $this->announce([self::profile(1), self::profile(2)], self::codes(...array_map(static fn (int $i): string => 'CODE' . $i, range(1, 23)))));

        $this->assertCount(20, self::codeFields($this->sent[0][1]));
        $this->assertCount(3, self::codeFields($this->sent[1][1]));
        $this->assertCount(23, $this->gameCodeRepository->announced());
    }

    public function testACodeWithoutRewardsStillHasAText(): void
    {
        $this->announce([self::profile(1)], [new RedeemCode('A')]);

        $this->assertSame(["`A`\nRewards unknown"], self::codeFields($this->sent[0][1]));
    }

    public function testAnAccountThatCannotRedeemGetsItsPlayerAndTheLinks(): void
    {
        $profile = self::profile(1);

        for ($run = 1; $run <= 2; ++$run) {
            $this->notifier->notifyProfile($profile, self::codes('A', 'B'), 'Not configured.', 'https://example.com/gift');
        }

        $this->assertCount(1, $this->sent);
        $embed = $this->sent[0][1];
        $this->assertSame(["[A](https://example.com/gift?code=A)\nCrystal x30", "[B](https://example.com/gift?code=B)\nCrystal x30"], self::codeFields($embed));
        $this->assertStringContainsString('Captain1', (string) $embed->getFields()[0]->getValue());

        // The site redeems them once the account works
        $this->assertSame(['A' => 'not_yet', 'B' => 'not_yet'], $this->redeemedCodeRepository->outcomes(1));
        $this->assertCount(2, $this->redeemedCodes->findOpen($profile, self::codes('A', 'B')));
    }

    public function testAnAccountThatCannotRedeemIsToldOnlyAboutTheNewCodes(): void
    {
        $profile = self::profile(1);
        $this->redeemedCodes->record($profile, self::codes('REDEEMED')[0], CodeOutcome::Redeemed, 0);
        $this->notifier->notifyProfile($profile, self::codes('REDEEMED', 'A'), 'Not configured.');

        $this->assertSame(1, $this->notifier->notifyProfile($profile, self::codes('REDEEMED', 'A', 'NEW'), 'Not configured.'));

        // A game without a page to redeem the codes has no link
        $this->assertSame([["`A`\nCrystal x30"], ["`NEW`\nCrystal x30"]], array_map(static fn (array $message): array => self::codeFields($message[1]), $this->sent));
        $this->assertSame(['REDEEMED' => 'redeemed', 'A' => 'not_yet', 'NEW' => 'not_yet'], $this->redeemedCodeRepository->outcomes(1));
    }

    /**
     * The codes of each profile are its own: the other profiles have to be told too.
     */
    public function testEachAccountThatCannotRedeemIsTold(): void
    {
        foreach ([1, 2] as $id) {
            $this->notifier->notifyProfile(self::profile($id), self::codes('A'), 'Not configured.');
        }

        $this->assertSame([['u1'], ['u2']], array_column($this->sent, 0));
    }

    public function testAnAccountThatCannotRedeemAndThatNothingReachesFindsTheCodesOnThePage(): void
    {
        $this->platforms = [];

        $this->assertSame(0, $this->notifier->notifyProfile(self::profile(1), self::codes('A'), 'Not configured.'));

        $this->assertSame([], $this->sent);
        $this->assertSame(['A' => 'not_yet'], $this->redeemedCodeRepository->outcomes(1));
    }

    public function testAFailedSendToAnAccountThatCannotRedeemRemembersNothing(): void
    {
        $this->sendingFails = true;
        try {
            $this->notifier->notifyProfile(self::profile(1), self::codes('A'), 'Not configured.');
            $this->fail('The error must reach the handler.');
        } catch (\RuntimeException) {
        }
        $this->assertSame([], $this->redeemedCodeRepository->codes);

        $this->sendingFails = false;
        $this->assertSame(1, $this->notifier->notifyProfile(self::profile(1), self::codes('A'), 'Not configured.'));
    }
}
