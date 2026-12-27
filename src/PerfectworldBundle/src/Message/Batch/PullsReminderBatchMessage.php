<?php

namespace App\PerfectworldBundle\Message\Batch;

use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Daily reminder to import the pulls of the Perfect World profiles ("pulls_reminder" task).
 */
#[AsMessage('perfectworld')]
class PullsReminderBatchMessage implements TaskMessageInterface
{
}
