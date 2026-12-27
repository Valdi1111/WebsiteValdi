<?php

namespace App\HoyoverseBundle\Model\Notes;

use App\CoreBundle\Model\LabeledInterface;

/**
 * Daily reward of the Adventurers' Guild, claimed by hand once the daily commissions are done.
 */
enum GenshinImpactExtraTaskReward: string implements LabeledInterface
{
    case NOT_CLAIMED = 'not_claimed';
    case CLAIMED = 'claimed';

    public function getLabel(): string
    {
        return match ($this) {
            self::NOT_CLAIMED => 'Not claimed yet',
            self::CLAIMED => 'Claimed',
        };
    }
}
