<?php

namespace App\GamesBundle\Model\CheckIn;

/**
 * When a user gets the summary of its check-ins.
 */
enum CheckInNotification: string
{
    case Always = 'always';
    /** Only for a failed claim, a captcha or no answer yet (then also how it ended), not for a lost session */
    case Problems = 'problems';
}
