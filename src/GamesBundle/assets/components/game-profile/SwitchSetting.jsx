import SettingRow from "@GamesBundle/components/SettingRow";
import { Form, Switch } from "antd";
import React from "react";

/**
 * A setting turned on and off, in the form of the settings drawer.
 */
export default function SwitchSetting({ name, label, description, disabled }) {
    return (
        <SettingRow label={label} description={description}>
            <Form.Item name={name} valuePropName="checked" noStyle>
                <Switch disabled={disabled} />
            </Form.Item>
        </SettingRow>
    );
}
