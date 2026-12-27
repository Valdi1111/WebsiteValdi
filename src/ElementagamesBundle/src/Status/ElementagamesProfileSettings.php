<?php

namespace App\ElementagamesBundle\Status;

use App\GamesBundle\Model\Profile\ProfileSetting;
use App\GamesBundle\Model\Profile\ProfileSettingKind;
use App\ElementagamesBundle\Model\Game\HasPullTrackerInterface;

/**
 * Settings of an Elementa Games game profile (ElementagamesGameProfile fields).
 *
 * Dependency-free, like HoyoverseProfileSettings: the profile normalizer reads it.
 */
final class ElementagamesProfileSettings
{
    /**
     * @return list<ProfileSetting>
     */
    public static function all(): array
    {
        return [
            new ProfileSetting('pulls_reminder', 'Pulls import reminder', ProfileSettingKind::Reminder, HasPullTrackerInterface::class, 'pullsReminder', 'pullsReminderDays', thresholdUnit: 'days'),
        ];
    }
}
