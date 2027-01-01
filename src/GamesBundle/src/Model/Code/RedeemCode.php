<?php

namespace App\GamesBundle\Model\Code;

/**
 * An active redeem code of a game, as listed by a redeem codes source.
 */
final readonly class RedeemCode
{
    /**
     * @param list<string> $rewards
     */
    public function __construct(
        public string $code,
        public array $rewards = [],
    ) {
    }

    /**
     * What tells two codes apart. A code is kept as its source writes it, because some games want the same case, but the
     * sources are not consistent, and a unique key of the database ignores the case.
     */
    public static function key(string $code): string
    {
        return mb_strtoupper($code);
    }
}
