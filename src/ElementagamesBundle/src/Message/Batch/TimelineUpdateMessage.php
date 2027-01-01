<?php

namespace App\ElementagamesBundle\Message\Batch;

use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Daily reading of the events and banners of the games of the provider ("timeline_update" task).
 */
#[AsMessage('elementagames')]
class TimelineUpdateMessage implements TaskMessageInterface
{
}
