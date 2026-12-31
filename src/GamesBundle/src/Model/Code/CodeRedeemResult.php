<?php

namespace App\GamesBundle\Model\Code;

/**
 * What a provider answered to a code. The message is shown to the user, and may hold a Markdown link.
 */
final readonly class CodeRedeemResult
{
    private function __construct(
        public bool $redeemed,
        public string $message,
    ) {
    }

    public static function redeemed(string $message): self
    {
        return new self(true, $message);
    }

    public static function refused(string $message): self
    {
        return new self(false, $message);
    }
}
