<?php

namespace App\KurogamesBundle\Model\Code;

/**
 * An active redeem code of a game, as listed by the redeem codes source.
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
}
