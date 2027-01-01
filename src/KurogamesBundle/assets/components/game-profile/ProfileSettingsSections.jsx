import CodeSettings from "@GamesBundle/components/game-profile/CodeSettings";
import { DailyWeeklySettings, StaminaSettings } from "@GamesBundle/components/game-profile/ReminderSettings";
import React from "react";

/**
 * Kuro Games setting sections rendered inside the shared GameProfileSettingsDrawer form.
 */
export default function ProfileSettingsSections(props) {
    return <>
        <CodeSettings {...props} />
        <StaminaSettings {...props} stamina="Waveplates" max={240} />
        <DailyWeeklySettings {...props} />
    </>;
}
