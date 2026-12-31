<?php

namespace App\HoyoverseBundle\Message\Batch;

use App\GamesBundle\Message\FeatureFlagMessageInterface;
use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Claims the daily HoYoLAB check-in reward of every eligible game profile ("hoyolab_check_in" task).
 */
#[AsMessage('hoyoverse')]
class HoyolabCheckInBatchMessage implements TaskMessageInterface, FeatureFlagMessageInterface
{
    public function getFeatureFlagField(): string
    {
        return 'hoyolabCheckIn';
    }
}