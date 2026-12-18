<?php

namespace App\ElementagamesBundle\Model\Gift;

/**
 * Outcome of a code redemption that Elementa accepted or already knew.
 */
final readonly class RedeemResult
{
    public const string REDEEMED = 'redeemed';
    public const string ALREADY_REDEEMED = 'already_redeemed';

    public function __construct(
        public string $status,
        public string $code,
        public string $message,
    ) {
    }
}
