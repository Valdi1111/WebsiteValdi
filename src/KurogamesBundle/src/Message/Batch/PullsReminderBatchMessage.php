<?php

namespace App\KurogamesBundle\Message\Batch;

use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Daily reminder to import the pulls of the Kuro Games profiles ("pulls_reminder" task).
 */
#[AsMessage('kurogames')]
class PullsReminderBatchMessage implements TaskMessageInterface
{
}
