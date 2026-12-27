<?php

namespace App\KurogamesBundle\Status;

use App\GamesBundle\Model\Game\HasDailiesInterface;
use App\GamesBundle\Model\Game\HasStaminaInterface;
use App\GamesBundle\Model\Game\HasWeekliesInterface;
use App\GamesBundle\Model\Profile\ProfileSetting;
use App\GamesBundle\Model\Profile\ProfileSettingKind;
use App\KurogamesBundle\Model\Game\GameInterface;
use App\KurogamesBundle\Model\Game\HasCodeNotificationsInterface;

/**
 * Settings of a Kuro Games game profile (KurogamesGameProfile fields), in the order of the settings drawer.
 *
 * Dependency-free, like HoyoverseProfileSettings: the profile normalizer reads it.
 */
final class KurogamesProfileSettings
{
    /**
     * @return list<ProfileSetting>
     */
    public static function all(): array
    {
        return [
            new ProfileSetting('code_redeem', 'Code notification', ProfileSettingKind::Automation, HasCodeNotificationsInterface::class, 'codeRedeem'),
            new ProfileSetting('stamina', 'Stamina reminder', ProfileSettingKind::Reminder, HasStaminaInterface::class, 'staminaCheck', 'staminaThreshold'),
            new ProfileSetting('dailies', 'Dailies reminder', ProfileSettingKind::Reminder, HasDailiesInterface::class, 'dailiesCheck'),
            new ProfileSetting('weeklies', 'Weeklies reminder', ProfileSettingKind::Reminder, HasWeekliesInterface::class, 'weekliesCheck'),
            // Every game of the provider has a pull tracker
            new ProfileSetting('pulls_reminder', 'Pulls import reminder', ProfileSettingKind::Reminder, GameInterface::class, 'pullsReminder', 'pullsReminderDays', thresholdUnit: 'days'),
        ];
    }
}
