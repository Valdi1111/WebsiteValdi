<?php

namespace App\GamesBundle\Model\CheckIn;

use App\GamesBundle\Model\Game\CheckInResult;

/**
 * How the check-in of a game profile ended, as the summary shows it.
 */
final readonly class CheckInOutcome
{
    private function __construct(
        public bool $problem,
        /** false for what the user already knows: a reward claimed before, a lost session (told once when it is lost) */
        public bool $isNews,
        public string $text,
    ) {
    }

    public static function fromResult(CheckInResult $result): self
    {
        if ($result->isAlreadySignedIn()) {
            return new self(false, false, 'already claimed');
        }

        $award = $result->getAwardData();
        $text = $award === null ? 'reward claimed' : $award->getName() . ($award->getCnt() > 0 ? ' ×' . $award->getCnt() : '');

        return new self(false, true, $result->getTotalSignDay() !== null ? sprintf('%s (day %d)', $text, $result->getTotalSignDay()) : $text);
    }

    /**
     * @param string $text what happened and what the player can do
     */
    public static function problem(string $text): self
    {
        return new self(true, true, $text);
    }

    public static function sessionLost(): self
    {
        return new self(true, false, 'session expired, log in again on the site');
    }
}
