import SettingRow from "@GamesBundle/components/SettingRow";
import createBackendApi from "@GamesBundle/components/BackendApi";
import { App, Button, Drawer, Flex, Form, Select, Spin, Switch, Typography } from "antd";
import React from "react";

// Core page, outside of the router of this app
const PROFILE_URL = "/profile";
const PLATFORMS = [
    { key: "discord", label: "Discord" },
    { key: "telegram", label: "Telegram" },
];
const CHECK_IN_OPTIONS = [
    { value: "always", label: "Every evening" },
    { value: "problems", label: "Only problems" },
];

/**
 * Where the user gets the notifications of every game: reminders, check-ins, codes and the state of the accounts. Which
 * ones to get is chosen in each game profile, except for the check-ins: every evening or only for a problem.
 */
export default function NotificationSettingsDrawer({ open, onClose }) {
    const app = App.useApp();
    const api = React.useMemo(() => createBackendApi("/api", app), [app]);
    const [form] = Form.useForm();
    // null until loaded, and after a failed request
    const [settings, setSettings] = React.useState(null);
    const [loading, setLoading] = React.useState(false);
    const [saving, setSaving] = React.useState(false);

    const handleAfterOpenChange = (opened) => {
        if (!opened) {
            setSettings(null);
            return;
        }
        setLoading(true);
        api.withErrorHandling().settings().get()
            .then(({ data }) => setSettings(data))
            .catch(() => {})
            .finally(() => setLoading(false));
    };

    const handleFinish = (values) => {
        setSaving(true);
        api.withLoadingMessage({
            key: "games-notification-settings",
            loadingContent: "Saving settings...",
            successContent: "Settings saved successfully",
        }).settings().update({
            // The switch of an account that is not linked is not shown: its choice stays for when it is linked
            notification_platforms: PLATFORMS.map(({ key }) => key)
                .filter((key) => values[key] ?? settings.notification_platforms.includes(key)),
            check_in_notification: values.check_in_notification,
        })
            .then(onClose)
            .catch(() => {})
            .finally(() => setSaving(false));
    };

    return (
        <Drawer
            title="Notifications"
            size={420}
            open={open}
            onClose={onClose}
            afterOpenChange={handleAfterOpenChange}
            destroyOnHidden
            footer={
                <Flex justify="end" gap={8}>
                    <Button onClick={onClose} disabled={saving}>Cancel</Button>
                    <Button type="primary" loading={saving} disabled={settings === null} onClick={() => form.submit()}>
                        Save
                    </Button>
                </Flex>
            }
        >
            <Spin spinning={loading}>
                <Typography.Paragraph type="secondary">
                    Where to receive the notifications of all your games. Each game profile chooses which ones to send.
                </Typography.Paragraph>
                {settings !== null && (
                    <Form form={form} onFinish={handleFinish} preserve={false}>
                        {PLATFORMS.map(({ key, label }) => (
                            <SettingRow
                                key={key}
                                label={label}
                                description={!settings.linked[key] && "Not linked: nothing can be sent here"}
                            >
                                {settings.linked[key] ? (
                                    <Form.Item
                                        name={key}
                                        valuePropName="checked"
                                        initialValue={settings.notification_platforms.includes(key)}
                                        noStyle
                                    >
                                        <Switch aria-label={label}/>
                                    </Form.Item>
                                ) : (
                                    <Button size="small" href={PROFILE_URL}>Link account</Button>
                                )}
                            </SettingRow>
                        ))}
                        <SettingRow
                            label="Daily check-in"
                            description="One message with all your games, when the last check-in has ended"
                        >
                            <Form.Item
                                name="check_in_notification"
                                initialValue={settings.check_in_notification}
                                noStyle
                            >
                                <Select options={CHECK_IN_OPTIONS} style={{ width: 160 }} aria-label="Daily check-in"/>
                            </Form.Item>
                        </SettingRow>
                    </Form>
                )}
            </Spin>
        </Drawer>
    );
}
