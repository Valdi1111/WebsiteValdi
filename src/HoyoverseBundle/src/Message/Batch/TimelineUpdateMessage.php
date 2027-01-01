<?php

namespace App\HoyoverseBundle\Message\Batch;

use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Daily reading of the events and banners of the games of the provider ("timeline_update" task).
 */
#[AsMessage('hoyoverse')]
class TimelineUpdateMessage implements TaskMessageInterface
{
}
