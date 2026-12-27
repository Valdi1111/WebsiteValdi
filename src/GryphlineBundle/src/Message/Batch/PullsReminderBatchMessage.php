<?php

namespace App\GryphlineBundle\Message\Batch;

use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Daily reminder to import the pulls of the Gryphline profiles ("pulls_reminder" task).
 */
#[AsMessage('gryphline')]
class PullsReminderBatchMessage implements TaskMessageInterface
{
}
