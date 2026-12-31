<?php

namespace App\HoyoverseBundle\Model\Diary;

/**
 * How the last sync of a currency of a month went.
 */
enum DiaryMonthStatus: string
{
    case Running = 'running';
    /** A page could not be downloaded, after its retries or at once when the session is lost: the next sync continues from it */
    case Failed = 'failed';
    /** Every page arrived, after the end of the month */
    case Complete = 'complete';
    /** Every page arrived, but the month was not over yet */
    case InProgress = 'in_progress';
    /** Every page arrived, but the entries do not add up to the total of HoYoLAB */
    case Mismatch = 'mismatch';
}
