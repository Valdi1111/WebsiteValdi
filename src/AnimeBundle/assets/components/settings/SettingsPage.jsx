import { useActivities } from "@CoreBundle/components/activity/ActivityProvider";
import usePageGap from "@CoreBundle/components/layout/usePageGap";
import PageBody from "@CoreBundle/components/layout/PageBody";
import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { PROVIDER_CATALOG } from "@AnimeBundle/components/downloads/downloadCatalogs";
import { ANIME_STATUS_CATALOG } from "@AnimeBundle/components/list-anime/listAnimeCatalogs";
import { errorDetail } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import ConfigurationCards, { CARD_GRID_STYLE } from "@AnimeBundle/components/settings/ConfigurationCards";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import SpinComponent from "@CoreBundle/components/SpinComponent";
import { SaveOutlined } from "@ant-design/icons";
import { Alert, App, Button, Card, Checkbox, Flex, Form, Grid, Input, Result, Segmented, Tag, Typography } from "antd";
import React from "react";

const TRACKER_OPTIONS = Object.values(TRACKER_CATALOG).map(({ key, label }) => ({ value: key, label }));
const PROVIDER_OPTIONS = Object.entries(PROVIDER_CATALOG).map(([value, { text }]) => ({ value, label: text }));
const STATUS_OPTIONS = Object.entries(ANIME_STATUS_CATALOG).map(([value, { text }]) => ({ value, label: text }));

/**
 * The user name on a tracker and the statuses of its list whose new episodes are downloaded automatically.
 *
 * @param {string} tracker key of TRACKER_CATALOG
 * @param {?string} defaultUser the user name of .env, which applies while the field is empty
 */
function TrackerCard({ tracker, defaultUser }) {
    const { label } = TRACKER_CATALOG[tracker];
    const isMain = Form.useWatch("main_tracker") === tracker;
    const statuses = Form.useWatch(["download_statuses", tracker]);

    return (
        <Card title={label} extra={isMain && <Tag color="blue" style={{ marginInlineEnd: 0 }}>Main tracker</Tag>}>
            <Form.Item
                name={["tracker_users", tracker]}
                label="User name"
                extra={defaultUser === null ? "There is no user name in .env." : `When empty: ${defaultUser}, from .env.`}
            >
                <Input placeholder={defaultUser} maxLength={100} allowClear autoComplete="off" spellCheck={false}/>
            </Form.Item>
            <Form.Item
                name={["download_statuses", tracker]}
                label="Statuses downloaded automatically"
                extra={isMain
                    ? (statuses?.length === 0 && "No status: no episode is downloaded automatically.")
                    : `Used only when ${label} is the main tracker.`}
                style={{ marginBottom: 0 }}
            >
                <Checkbox.Group options={STATUS_OPTIONS}/>
            </Form.Item>
        </Card>
    );
}

/**
 * The Settings page of the anime admins (GET and PUT /api/settings): the choices they can change, in a form, and below
 * it the rest of the configuration, only shown.
 */
export default function SettingsPage() {
    const api = useBackendApi();
    const { message } = App.useApp();
    const { refresh: refreshActivities } = useActivities();
    const isMobile = Grid.useBreakpoint().sm === false;
    const gap = usePageGap(16);
    const [form] = Form.useForm();
    const [data, setData] = React.useState(null);
    const [loading, setLoading] = React.useState(true);
    const [saving, setSaving] = React.useState(false);
    const [error, setError] = React.useState(null);

    const load = React.useCallback(() => {
        setLoading(true);
        api
            .withErrorHandling()
            .settings()
            .get()
            .then(res => setData(res.data))
            // The message is already shown
            .catch(() => {})
            .finally(() => setLoading(false));
    }, [api]);

    React.useEffect(() => load(), [load]);

    const save = values => {
        setSaving(true);
        setError(null);
        api.settings()
            .save(values)
            .then(res => {
                form.setFieldsValue(res.data.settings);
                const lists = res.data.refreshed.map(tracker => TRACKER_CATALOG[tracker].label).join(" and ");
                refreshActivities();
                message.success(lists ? `Settings saved. The ${lists} lists are being refreshed.` : "Settings saved.");
            }, err => setError(errorDetail(err, "The settings could not be saved.")))
            .finally(() => setSaving(false));
    };

    if (data === null) {
        return (
            <SpinComponent loading={loading}>
                <Result
                    status="warning"
                    style={{ margin: "auto" }}
                    title="The settings could not be loaded"
                    extra={<Button onClick={load}>Try again</Button>}
                />
            </SpinComponent>
        );
    }

    return (
        <PageBody>
            <Flex vertical gap={gap}>
                <Form form={form} layout="vertical" initialValues={data.settings} onFinish={save} disabled={saving}>
                    <Flex vertical gap={gap} align="flex-start">
                        <div style={{ ...CARD_GRID_STYLE, gap }}>
                            <Card title="Main tracker and provider">
                                <Form.Item
                                    name="main_tracker"
                                    label="Main tracker"
                                    extra="Its lists are refreshed every night, and they decide which new episodes are downloaded automatically. The downloads added by hand do not depend on it."
                                >
                                    <Segmented options={TRACKER_OPTIONS}/>
                                </Form.Item>
                                <Form.Item
                                    name="main_provider"
                                    label="Main provider"
                                    extra="The only site where new episodes are looked for and downloaded automatically. When you change it, every series continues from the new site, and the episodes you have are not downloaded again."
                                    style={{ marginBottom: 0 }}
                                >
                                    <Segmented options={PROVIDER_OPTIONS}/>
                                </Form.Item>
                            </Card>
                            {Object.keys(TRACKER_CATALOG).map(tracker => (
                                <TrackerCard
                                    key={tracker}
                                    tracker={tracker}
                                    defaultUser={data.configuration.trackers[tracker].default_user}
                                />
                            ))}
                        </div>
                        {error && <Alert type="error" showIcon title="The settings were not saved" description={error} style={{ width: "100%" }}/>}
                        <Button type="primary" htmlType="submit" icon={<SaveOutlined/>} loading={saving} block={isMobile}>Save</Button>
                    </Flex>
                </Form>

                <div>
                    <Typography.Title level={4} style={{ marginTop: 8, marginBottom: 0 }}>Current configuration</Typography.Title>
                    <Typography.Text type="secondary">
                        Only shown here: these values are in .env.local, in config/packages/anime.yaml and in the code.
                    </Typography.Text>
                </div>
                <ConfigurationCards configuration={data.configuration}/>
            </Flex>
        </PageBody>
    );
}
