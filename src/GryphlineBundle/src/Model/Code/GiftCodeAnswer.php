<?php

namespace App\GryphlineBundle\Model\Code;

/**
 * Answer of Gryphline to a redeem code. The message is shown to the user.
 */
final readonly class GiftCodeAnswer
{
    public const int TOO_MANY_ATTEMPTS = 15001;

    public GiftCodeOutcome $outcome;

    public string $message;

    public function __construct(
        public int $code,
        string $apiMessage = '',
    ) {
        $this->outcome = GiftCodeOutcome::fromApiCode($code);
        $this->message = match (true) {
            $code === 0 => 'Code redeemed: the rewards arrive in the in-game mail.',
            // "no role found"
            $code === 12001 => 'Gryphline could not verify your character. It needs a name and the Mail feature unlocked.',
            $apiMessage !== '' => $apiMessage,
            default => sprintf('Gryphline refused the code (%d).', $code),
        };
    }
}
