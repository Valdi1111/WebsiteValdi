<?php

namespace App\HoyoverseBundle\Message\Batch;

use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Daily reminder to import the pulls of the HoYoverse profiles ("pulls_reminder" task).
 */
#[AsMessage('hoyoverse')]
class PullsReminderBatchMessage implements TaskMessageInterface
{
}
