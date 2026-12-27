<?php

namespace App\ElementagamesBundle\Message\Batch;

use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Daily reminder to import the pulls of the Elementa Games profiles ("pulls_reminder" task).
 */
#[AsMessage('elementagames')]
class PullsReminderBatchMessage implements TaskMessageInterface
{
}
