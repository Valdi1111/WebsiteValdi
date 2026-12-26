<?php

namespace App\KurogamesBundle\Message\Batch;

use App\GamesBundle\Message\FeatureFlagMessageInterface;
use App\GamesBundle\Message\RegionalTaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Reminds to complete the daily activity before the daily reset ("dailies_reminder" task).
 *
 * Regional: one message per server region (the "timezone" is the region key of kurogames.timezones, stored in
 * the parsedTimezone column of the game profiles).
 */
#[AsMessage('kurogames')]
class DailiesReminderBatchMessage implements RegionalTaskMessageInterface, FeatureFlagMessageInterface
{
    public function __construct(
        private readonly string $timezone,
    ) {
    }

    public function getFeatureFlagField(): string
    {
        return 'dailiesCheck';
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function __toString(): string
    {
        return $this->timezone;
    }
}
