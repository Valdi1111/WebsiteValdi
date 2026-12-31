<?php

namespace App\KurogamesBundle\Message\Profile;

use App\GamesBundle\Message\PacedMessageInterface;
use App\GamesBundle\Message\ProfileTaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Imports the convene history of one banner type (cardPoolType 1-13) of a game profile, for a URL import.
 *
 * The message only names the operation: the history URL, whose short-lived record id is the only credential of
 * the convene record API, waits next to the operation (PullOperationTracker::getConveneUrl()). A message can be
 * retried or parked in the failure transport, where the URL must never end.
 */
#[AsMessage('kurogames_pulls')]
class ImportConveneRecordsMessage implements ProfileTaskMessageInterface, PacedMessageInterface
{
    /**
     * @param int $lockAttempt    Times this type was queued again because the profile was locked
     * @param int $expiredAttempt Times this type was queued again after an ambiguous "code -1" of the API
     */
    public function __construct(
        private readonly string $operationId,
        private readonly int $gameProfileId,
        private readonly int $cardPoolType,
        private readonly int $lockAttempt = 0,
        private readonly int $expiredAttempt = 0,
    ) {
    }

    public function getOperationId(): string
    {
        return $this->operationId;
    }

    public function getGameProfileId(): int
    {
        return $this->gameProfileId;
    }

    public function getCardPoolType(): int
    {
        return $this->cardPoolType;
    }

    public function getLockAttempt(): int
    {
        return $this->lockAttempt;
    }

    public function getExpiredAttempt(): int
    {
        return $this->expiredAttempt;
    }

    public static function getPaceKey(): string
    {
        return 'kurogames_pulls';
    }
}
