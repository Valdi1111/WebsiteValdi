import usePageGap from "@CoreBundle/components/layout/usePageGap";
import { PROVIDER_CATALOG } from "@AnimeBundle/components/downloads/downloadCatalogs";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import RelativeTime from "@CoreBundle/components/admin/RelativeTime";
import { Card, Descriptions, Flex, Tag, Typography } from "antd";
import React from "react";

const { Link, Text } = Typography;

/** The blocks of the Settings page: as many side by side as the width allows, one per row on a phone */
export const CARD_GRID_STYLE = {
    display: "grid",
    gridTemplateColumns: "repeat(auto-fit, minmax(min(100%, 340px), 1fr))",
    alignItems: "start",
    width: "100%",
};

function InfoCard({ title, items }) {
    return (
        <Card title={title} size="small" styles={{ body: { padding: 0 } }}>
            <Descriptions
                bordered
                size="small"
                column={1}
                styles={{ label: { width: "34%" }, content: { overflowWrap: "anywhere" } }}
                items={items.map(item => ({ key: item.label, ...item }))}
            />
        </Card>
    );
}

const address = url => <Link href={url} target="_blank" rel="noreferrer">{url}</Link>;
const path = value => value ? <Text code copyable>{value}</Text> : <Tag>Not set</Tag>;
const secret = isSet => isSet ? <Tag color="success">Set</Tag> : <Tag>Not set</Tag>;

const minutes = seconds => seconds / 60;
const listFormat = new Intl.ListFormat("en");

/**
 * What the configuration files and the code decide, read only. A secret only says whether it is set: the server never
 * sends its value.
 *
 * @param {AnimeConfiguration} configuration
 */
export default function ConfigurationCards({ configuration }) {
    const gap = usePageGap(16);
    const { trackers, providers, folders, yt_dlp: ytDlp, schedule, retries } = configuration;
    const delays = retries.download_delays.map(delay => String(minutes(delay)));

    return (
        <div style={{ ...CARD_GRID_STYLE, gap }}>
            <InfoCard
                title="Addresses"
                items={[
                    ...Object.entries(providers).map(([provider, { url }]) => ({ label: PROVIDER_CATALOG[provider].text, children: address(url) })),
                    { label: "AnimeWorld socket", children: <Text>{providers.animeworld.api_url}</Text> },
                    ...Object.entries(trackers).flatMap(([tracker, { url, api_url: apiUrl }]) => [
                        { label: TRACKER_CATALOG[tracker].label, children: address(url) },
                        { label: `${TRACKER_CATALOG[tracker].label} API`, children: <Text>{apiUrl}</Text> },
                    ]),
                ]}
            />
            <InfoCard
                title="Folders and yt-dlp"
                items={[
                    { label: "Series library", children: path(folders.series) },
                    { label: "Temp folder, in the series library", children: path(folders.temp) },
                    { label: "Films library", children: path(folders.films) },
                    { label: "yt-dlp", children: path(ytDlp) },
                ]}
            />
            <InfoCard
                title="Scheduled checks"
                items={schedule.map(({ task, trigger, next_run_at: nextRunAt }) => ({
                    key: task,
                    label: trigger,
                    children: (
                        <Flex vertical>
                            <Text>{task}</Text>
                            {nextRunAt && <Text type="secondary">Next run <RelativeTime iso={nextRunAt}/></Text>}
                        </Flex>
                    ),
                }))}
            />
            <InfoCard
                title="Automatic downloads"
                items={[
                    // The part of the home page that AnimeWorldProvider::fetchLatestEpisodeUrls() reads
                    { label: "Language", children: "Subtitled only: the check of the new episodes skips the dubbed ones" },
                    { label: "Retries of a failed download", children: `${delays.length}, after ${listFormat.format(delays)} minutes` },
                    { label: "Retries without a download link", children: `${retries.link_retries}, one every ${minutes(retries.link_delay)} minutes` },
                ]}
            />
            <InfoCard
                title="API keys"
                items={[
                    ...Object.entries(trackers).flatMap(([tracker, { client_id: clientId, client_secret: clientSecret }]) => [
                        { label: `${TRACKER_CATALOG[tracker].label} client id`, children: secret(clientId) },
                        { label: `${TRACKER_CATALOG[tracker].label} client secret`, children: secret(clientSecret) },
                    ]),
                    { label: "AnimeWorld client id", children: secret(providers.animeworld.client_id) },
                    { label: "AnimeWorld API key", children: secret(providers.animeworld.api_key) },
                ]}
            />
        </div>
    );
}
