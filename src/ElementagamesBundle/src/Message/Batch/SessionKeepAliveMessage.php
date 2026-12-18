<?php

namespace App\ElementagamesBundle\Message\Batch;

use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Keep the session of every Elementa Games account alive (weekly task session_keep_alive).
 */
#[AsMessage('elementagames')]
class SessionKeepAliveMessage implements TaskMessageInterface
{
}
