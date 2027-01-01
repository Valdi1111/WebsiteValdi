import SwitchSetting from "@GamesBundle/components/game-profile/SwitchSetting";
import SettingRow from "@GamesBundle/components/SettingRow";
import ThresholdInput from "@GamesBundle/components/ThresholdInput";
import { Divider, Form } from "antd";
import React from "react";

/**
 * Settings of the stamina reminder. A section shows only the settings that the backend exposes for the profile.
 *
 * @param {Object} props
 * @param {string} [props.stamina] name of the stamina in the game (e.g. "Waveplates")
 * @param {string} [props.title] title of the section, when it holds more than the stamina
 * @param {number} props.max most stamina a player can have
 * @param {React.ReactNode} [props.children] other settings of the section
 */
export function StaminaSettings({ supports, hasAny, isProfileActive, stamina = "Stamina", title = stamina, max, children }) {
    return (hasAny("stamina_check", "stamina_threshold") || children) && <>
        <Divider titlePlacement="start">
            <strong>{title}</strong>
        </Divider>
        {supports("stamina_check") && (
            <SwitchSetting
                name="stamina_check"
                label={`${stamina} Reminder`}
                description="Check it periodically and send a notification when it reaches the threshold"
                disabled={!isProfileActive}
            />
        )}
        {supports("stamina_threshold") && (
            <SettingRow
                label={`${stamina} Threshold`}
                description="Amount that sends the notification (Off = only when it is full)"
            >
                <Form.Item name="stamina_threshold" noStyle>
                    <ThresholdInput min={-1} max={max} step={10} width={120} disabled={!isProfileActive} />
                </Form.Item>
            </SettingRow>
        )}
        {children}
    </>;
}

/**
 * Settings of the reminders of the daily and weekly tasks.
 *
 * @param {Object} props
 * @param {React.ReactNode} [props.children] other settings of the section, before the reminders
 */
export function DailyWeeklySettings({ supports, hasAny, isProfileActive, children }) {
    return (hasAny("dailies_check", "weeklies_check") || children) && <>
        <Divider titlePlacement="start">
            <strong>Daily & Weekly Tasks</strong>
        </Divider>
        {children}
        {supports("dailies_check") && (
            <SwitchSetting
                name="dailies_check"
                label="Dailies Reminder"
                description="Send a notification when the daily tasks are not complete before the daily reset"
                disabled={!isProfileActive}
            />
        )}
        {supports("weeklies_check") && (
            <SwitchSetting
                name="weeklies_check"
                label="Weeklies Reminder"
                description="Send a notification when the weekly tasks are not complete before the weekly reset"
                disabled={!isProfileActive}
            />
        )}
    </>;
}
