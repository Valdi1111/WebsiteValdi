<?php

namespace App\Tests\GryphlineBundle\Model;

use App\GryphlineBundle\Model\Code\GiftCodeOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every code that the redemption page of the game knows (2027-01-01), and one that it does not.
 */
class GiftCodeOutcomeTest extends TestCase
{
    /**
     * @return iterable<string, array{GiftCodeOutcome, list<int>}>
     */
    public static function codes(): iterable
    {
        yield 'redeemed' => [GiftCodeOutcome::Redeemed, [0]];
        yield 'useless' => [GiftCodeOutcome::Useless, [11000, 11003, 11004, 11005, 11007, 11010, 13001, 13002, 13003]];
        yield 'by hand' => [GiftCodeOutcome::ByHand, [11002, 11008, 11009, 11011, 12001, 12003, 12004, 13004, 99999]];
        yield 'later' => [GiftCodeOutcome::Later, [11006, 12002, 13005, 15001]];
    }

    /**
     * @param list<int> $codes
     */
    #[DataProvider('codes')]
    public function testOutcomeOfEachCode(GiftCodeOutcome $outcome, array $codes): void
    {
        foreach ($codes as $code) {
            $this->assertSame($outcome, GiftCodeOutcome::fromApiCode($code), (string) $code);
        }
    }
}
