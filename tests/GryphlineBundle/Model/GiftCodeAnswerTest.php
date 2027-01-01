<?php

namespace App\Tests\GryphlineBundle\Model;

use App\GamesBundle\Model\Code\CodeOutcome;
use App\GryphlineBundle\Model\Code\GiftCodeAnswer;
use App\GryphlineBundle\Model\Code\GiftCodeOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What is saved about a code after each answer, and the message that the user reads.
 */
class GiftCodeAnswerTest extends TestCase
{
    /**
     * @return iterable<string, array{GiftCodeOutcome, ?CodeOutcome, list<int>}>
     */
    public static function answers(): iterable
    {
        yield 'redeemed' => [GiftCodeOutcome::Redeemed, CodeOutcome::Redeemed, [0]];
        yield 'already used by the player' => [GiftCodeOutcome::Useless, CodeOutcome::AlreadyUsed, [11005, 11010]];
        yield 'useless' => [GiftCodeOutcome::Useless, CodeOutcome::Refused, [11000, 11003, 11004, 11007, 13001, 13002, 13003]];
        yield 'by hand' => [GiftCodeOutcome::ByHand, CodeOutcome::ByHand, [11002, 11008, 11009, 11011, 12001, 12003, 12004, 13004, 99999]];
        // To send again: nothing to save
        yield 'later' => [GiftCodeOutcome::Later, null, [11006, 12002, 13005, 15001]];
    }

    /**
     * @param list<int> $codes
     */
    #[DataProvider('answers')]
    public function testWhatIsSaved(GiftCodeOutcome $outcome, ?CodeOutcome $saved, array $codes): void
    {
        foreach ($codes as $code) {
            $answer = new GiftCodeAnswer($code);

            $this->assertSame($outcome, $answer->outcome, (string) $code);
            $this->assertSame($saved, $answer->toCodeOutcome(), (string) $code);
        }
    }

    public function testEveryOutcomeIsCovered(): void
    {
        $outcomes = array_unique(array_column(iterator_to_array(self::answers()), 0), \SORT_REGULAR);

        $this->assertEqualsCanonicalizing(array_column(GiftCodeOutcome::cases(), 'name'), array_column($outcomes, 'name'));
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function messages(): iterable
    {
        yield 'redeemed, without a message of Gryphline' => [0, '', 'Code redeemed: the rewards arrive in the in-game mail.'];
        yield 'redeemed, with one' => [0, 'OK', 'Code redeemed: the rewards arrive in the in-game mail.'];
        yield 'the message of Gryphline' => [11005, 'The code has already been used by you.', 'The code has already been used by you.'];
        yield 'no character found, which Gryphline does not explain' => [12001, 'no role found', 'Gryphline could not verify your character. It needs a name and the Mail feature unlocked.'];
        yield 'refused without a message' => [11004, '', 'Gryphline refused the code (11004).'];
    }

    #[DataProvider('messages')]
    public function testOnlyARedeemedCodeIsToldAsRedeemed(int $code, string $apiMessage, string $message): void
    {
        $answer = new GiftCodeAnswer($code, $apiMessage);

        $this->assertSame($message, $answer->message);
        $this->assertSame($code === 0, $answer->toCodeOutcome() === CodeOutcome::Redeemed);
    }
}
