<?php

namespace App\PerfectworldBundle\Status;

use App\GamesBundle\Model\Game\HasCodeNotificationsInterface;
use App\GamesBundle\Model\Profile\ProfileSetting;
use App\GamesBundle\Model\Profile\ProfileSettingKind;
use App\PerfectworldBundle\Model\Game\HasPullTrackerInterface;

/**
 * Settings of a Perfect World game profile (PerfectworldGameProfile fields).
 *
 * Dependency-free, like HoyoverseProfileSettings: the profile normalizer reads it.
 */
final class PerfectworldProfileSettings
{
    /**
     * @return list<ProfileSetting>
     */
    public static function all(): array
    {
        return [
            new ProfileSetting('code_redeem', 'Code notification', ProfileSettingKind::Automation, HasCodeNotificationsInterface::class, 'codeRedeem'),
            new ProfileSetting('pulls_reminder', 'Pulls import reminder', ProfileSettingKind::Reminder, HasPullTrackerInterface::class, 'pullsReminder', 'pullsReminderDays', thresholdUnit: 'days'),
        ];
    }
}
