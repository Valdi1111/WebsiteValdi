import CheckInSettings from "@GamesBundle/components/game-profile/CheckInSettings";
import CodeSettings from "@GamesBundle/components/game-profile/CodeSettings";
import PullsSyncSettings from "@GamesBundle/components/game-profile/PullsSyncSettings";
import { DailyWeeklySettings, StaminaSettings } from "@GamesBundle/components/game-profile/ReminderSettings";
import React from "react";

/**
 * Gryphline setting sections rendered inside the shared GameProfileSettingsDrawer form.
 */
export default function ProfileSettingsSections(props) {
    return <>
        <CheckInSettings {...props} service="SKPort" prefix="skport" />
        <CodeSettings {...props} isAutomatic />
        <PullsSyncSettings {...props} />
        <StaminaSettings {...props} max={360} />
        <DailyWeeklySettings {...props} />
    </>;
}
