<?php

namespace App\HoyoverseBundle\Message\Batch;

use App\GamesBundle\Message\FeatureFlagMessageInterface;
use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Starts the diary sync of the months that are over, still available on HoYoLAB and not complete, for the profiles with
 * the diary sync on. It runs every day: last month is downloaded when it is over, a month that failed is taken again.
 */
#[AsMessage('hoyoverse')]
class SyncDiaryBatchMessage implements TaskMessageInterface, FeatureFlagMessageInterface
{
    public function getFeatureFlagField(): string
    {
        return 'syncDiary';
    }
}
