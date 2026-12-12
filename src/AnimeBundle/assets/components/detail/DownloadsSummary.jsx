import { useDetailDrawer } from "@AnimeBundle/components/detail/DetailDrawerContext";
import {
    DOWNLOAD_REMOVED_TAG,
    DOWNLOAD_STATE_CATALOG,
} from "@AnimeBundle/components/downloads/downloadCatalogs";
import { CatalogTag } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { formatDateTimeFromIso } from "@CoreBundle/format-utils";
import { Empty, Space, Table, Tag, Tooltip, Typography } from "antd";
import React from "react";

const { Text } = Typography;

const noMargin = { marginInlineEnd: 0 };

/**
 * The downloads of a series in a detail (season folder, anime of the list), as the server summarizes them
 * (DownloadsSummary of BackendApi): one tag per state with its count, then a compact table of the latest ones
 * (episode, state, file, completed) whose rows open the download detail in the same drawer ("Back" returns here).
 * "Latest N of total" says when the table does not list them all.
 *
 * @param {?DownloadsSummary} summary
 * @param {string} emptyText shown when the series has no download
 */
export default function DownloadsSummary({ summary, emptyText }) {
    const { openDetail } = useDetailDrawer();

    if (!summary) {
        return null;
    }
    const { total, by_state: byState = {}, recent = [] } = summary;
    if (total === 0) {
        return <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description={emptyText} />;
    }

    // Catalog order first, then any state the interface does not know yet
    const states = [
        ...Object.keys(DOWNLOAD_STATE_CATALOG).filter(state => byState[state] > 0),
        ...Object.keys(byState).filter(state => !DOWNLOAD_STATE_CATALOG[state] && byState[state] > 0),
    ];

    const columns = [
        {
            title: "Episode",
            dataIndex: "episode",
            width: 90,
            render: episode => episode ?? "-",
        },
        {
            title: "State",
            dataIndex: "state",
            width: 190,
            render: (state, row) => (
                <Space size={[4, 4]} wrap>
                    <CatalogTag catalog={DOWNLOAD_STATE_CATALOG} value={state} style={noMargin} />
                    {row.removed_at && (
                        <Tooltip title={`${DOWNLOAD_REMOVED_TAG.description} Marked on ${formatDateTimeFromIso(row.removed_at)}.`}>
                            <Tag color={DOWNLOAD_REMOVED_TAG.color} icon={DOWNLOAD_REMOVED_TAG.icon} style={noMargin}>
                                {DOWNLOAD_REMOVED_TAG.text}
                            </Tag>
                        </Tooltip>
                    )}
                </Space>
            ),
        },
        {
            title: "File",
            dataIndex: "file",
            ellipsis: { showTitle: false },
            render: file => file
                ? <Tooltip title={file} placement="topLeft">{file}</Tooltip>
                : <Text type="secondary">No file name yet</Text>,
        },
        {
            title: "Completed",
            dataIndex: "completed",
            width: 170,
            render: completed => formatDateTimeFromIso(completed, "-"),
        },
    ];

    return (
        <Space orientation="vertical" size={8} style={{ width: "100%" }}>
            <div style={{ display: "flex", flexWrap: "wrap", gap: 4, alignItems: "center" }}>
                <Tag style={noMargin}>{total} download(s)</Tag>
                {states.map(state => {
                    const config = DOWNLOAD_STATE_CATALOG[state];
                    return (
                        <Tag key={state} color={config?.color} icon={config?.icon} style={noMargin}>
                            {config?.text ?? state}: {byState[state]}
                        </Tag>
                    );
                })}
            </div>
            <Text type="secondary">
                {total > recent.length ? `Latest ${recent.length} of ${total}.` : `All ${total}.`}
                {" "}Click a row to open the download.
            </Text>
            <Table
                size="small"
                rowKey="id"
                columns={columns}
                dataSource={recent}
                scroll={{ x: 640 }}
                pagination={{ pageSize: 10, size: "small", hideOnSinglePage: true, showSizeChanger: false }}
                onRow={row => ({
                    onClick: () => openDetail({ type: "download", id: row.id }),
                    style: { cursor: "pointer" },
                })}
            />
        </Space>
    );
}
