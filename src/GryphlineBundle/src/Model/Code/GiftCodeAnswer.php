<?php

namespace App\GryphlineBundle\Model\Code;

use App\GamesBundle\Model\Code\CodeOutcome;

/**
 * Answer of Gryphline to a redeem code. The message is shown to the user.
 */
final readonly class GiftCodeAnswer
{
    public const int TOO_MANY_ATTEMPTS = 15001;

    private const array ALREADY_USED = [11005, 11010];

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

    /**
     * What to save about the code, null when it has to be sent again.
     */
    public function toCodeOutcome(): ?CodeOutcome
    {
        return match ($this->outcome) {
            GiftCodeOutcome::Redeemed => CodeOutcome::Redeemed,
            GiftCodeOutcome::Useless => in_array($this->code, self::ALREADY_USED, true) ? CodeOutcome::AlreadyUsed : CodeOutcome::Refused,
            GiftCodeOutcome::ByHand => CodeOutcome::ByHand,
            GiftCodeOutcome::Later => null,
        };
    }
}
