<?php

namespace App\GamesBundle\Message\CheckIn;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Sends the summary of the check-ins of a user, unless it was already sent.
 */
#[AsMessage('core_async')]
final readonly class SendCheckInSummaryMessage
{
    /**
     * @param bool $isLimit the time is over: the summary goes also without the check-ins that have not ended
     */
    public function __construct(
        public string $task,
        public int $userId,
        public bool $isLimit,
    ) {
    }
}
