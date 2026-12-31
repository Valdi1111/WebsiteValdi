<?php

namespace App\GryphlineBundle\Message\Batch;

use App\GamesBundle\Message\FeatureFlagMessageInterface;
use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Second check-in pass over every eligible profile: claims a reward still unclaimed before the daily reset.
 */
#[AsMessage('gryphline')]
class SkportMissedCheckInBatchMessage implements TaskMessageInterface, FeatureFlagMessageInterface
{
    public function getFeatureFlagField(): string
    {
        return 'skportMissedCheckIn';
    }
}
