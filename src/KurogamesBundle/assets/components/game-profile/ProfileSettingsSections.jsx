import SettingRow from "@GamesBundle/components/SettingRow";
import ThresholdInput from "@GamesBundle/components/ThresholdInput";
import { Divider, Form, Switch } from "antd";
import React from "react";

/**
 * Kuro Games setting sections rendered inside the shared GameProfileSettingsDrawer form.
 * A section shows only the settings the backend exposes for the profile.
 */
export default function ProfileSettingsSections({ supports, hasAny, isProfileActive }) {
    return <>
        {/* Redeem codes */}
        {supports("code_redeem") && (
            <>
                <Divider titlePlacement="start">
                    <strong>Redeem Codes</strong>
                </Divider>
                <SettingRow
                    label="New Code Notification"
                    description="Send a notification when new redeem codes are published (codes are redeemed in game)"
                >
                    <Form.Item name="code_redeem" valuePropName="checked" noStyle>
                        <Switch disabled={!isProfileActive} />
                    </Form.Item>
                </SettingRow>
            </>
        )}

        {/* Waveplates */}
        {hasAny("stamina_check", "stamina_threshold") && (
            <>
                <Divider titlePlacement="start">
                    <strong>Waveplates</strong>
                </Divider>
                {supports("stamina_check") && (
                    <SettingRow
                        label="Waveplates Alert"
                        description="Check Waveplates periodically and send alert when approaching threshold"
                    >
                        <Form.Item name="stamina_check" valuePropName="checked" noStyle>
                            <Switch disabled={!isProfileActive} />
                        </Form.Item>
                    </SettingRow>
                )}
                {supports("stamina_threshold") && (
                    <SettingRow
                        label="Waveplates Threshold"
                        description="Trigger alert when Waveplates reach this amount (Off = alert only at maximum capacity)"
                    >
                        <Form.Item name="stamina_threshold" noStyle>
                            <ThresholdInput min={-1} max={240} step={10} width={120} disabled={!isProfileActive} />
                        </Form.Item>
                    </SettingRow>
                )}
            </>
        )}

        {/* Daily activity & weekly challenges */}
        {hasAny("dailies_check", "weeklies_check") && (
            <>
                <Divider titlePlacement="start">
                    <strong>Daily Activity & Weekly Challenges</strong>
                </Divider>
                {supports("dailies_check") && (
                    <SettingRow
                        label="Dailies Check"
                        description="Send alert when the daily activity is not complete before daily reset"
                    >
                        <Form.Item name="dailies_check" valuePropName="checked" noStyle>
                            <Switch disabled={!isProfileActive} />
                        </Form.Item>
                    </SettingRow>
                )}
                {supports("weeklies_check") && (
                    <SettingRow
                        label="Weeklies Check"
                        description="Send alert when weekly challenges are left before weekly reset"
                    >
                        <Form.Item name="weeklies_check" valuePropName="checked" noStyle>
                            <Switch disabled={!isProfileActive} />
                        </Form.Item>
                    </SettingRow>
                )}
            </>
        )}
    </>;
}
