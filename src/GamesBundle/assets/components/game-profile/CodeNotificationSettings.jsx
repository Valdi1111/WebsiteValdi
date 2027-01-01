import SettingRow from "@GamesBundle/components/SettingRow";
import { Divider, Form, Switch } from "antd";
import React from "react";

/**
 * "Redeem Codes" section of the settings drawer, for the games whose codes are only notified. Nothing when the profile
 * has no such setting.
 */
export default function CodeNotificationSettings({ supports, isProfileActive }) {
    return supports("code_redeem") && <>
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
    </>;
}
