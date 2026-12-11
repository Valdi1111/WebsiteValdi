import React, { useState } from "react";
import { Button, Grid } from "antd";
import { PlusOutlined } from "@ant-design/icons";
import DownloadAddModal from "@AnimeBundle/components/downloads/DownloadAddModal";
import DownloadDetailModal from "@AnimeBundle/components/downloads/DownloadDetailModal";
import { DOWNLOAD_STATE_CATALOG } from "@AnimeBundle/components/downloads/downloadCatalogs";
import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import RemoteTable from "@CoreBundle/components/standard-table/RemoteTable.jsx";
import { formatDateTimeFromIso } from "@CoreBundle/format-utils";

const { useBreakpoint } = Grid;

const PROVIDER_CATALOG = {
    animeworld: { text: "AnimeWorld", color: "volcano" },
    animeunity: { text: "AnimeUnity", color: "purple" },
};

const TRACKER_TAG_CATALOG = {
    myanimelist: { text: "MyAnimeList", color: "blue" },
    anilist: { text: "AniList", color: "geekblue" },
};

/**
 * State tooltip: the error of the last finished attempt and the pending automatic retry, if any.
 * While an automatic retry waits, the download keeps its error state.
 */
function stateTooltip(_, record) {
    const lines = [];
    if (record.last_error) {
        lines.push(record.last_error);
    }
    if (record.next_retry_at) {
        lines.push(`Automatic retry #${record.retry_index} at ${formatDateTimeFromIso(record.next_retry_at)}`);
    }
    return lines.length > 0 ? lines.map(line => <div key={line}>{line}</div>) : null;
}

export default function DownloadsTable() {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;

    const [addModalOpen, setAddModalOpen] = useState(false);
    const [detailModalOpen, setDetailModalOpen] = useState(false);
    const [selectedId, setSelectedId] = useState(null);
    const api = useBackendApi();

    const columns = [
        {
            title: "ID",
            dataIndex: "id",
            fixed: "left",
            sorter: true,
            defaultSortOrder: "descend",
            filterType: "number",
            filterOperators: ["eq", "gt", "lt"],
        },
        {
            title: "Provider",
            dataIndex: "provider",
            valueType: "tags",
            filterType: "tags",
            tagCatalog: PROVIDER_CATALOG,
        },
        {
            title: "Tracker",
            dataIndex: "tracker",
            valueType: "tags",
            filterType: "tags",
            tagCatalog: TRACKER_TAG_CATALOG,
        },
        {
            title: "Episode URL",
            dataIndex: "episode_url",
            filterType: "text",
            ellipsis: true,
        },
        {
            title: "Folder",
            dataIndex: "folder",
            filterType: "text",
        },
        {
            title: "Episode",
            dataIndex: "episode",
            filterType: "number",
        },
        {
            title: "State",
            dataIndex: "state",
            valueType: "tags",
            filterType: "tags",
            tagCatalog: DOWNLOAD_STATE_CATALOG,
            tooltip: stateTooltip,
        },
        {
            title: "Attempts",
            dataIndex: "attempts_count",
            align: "center",
        },
        {
            // Not a table field on the server: no filter, no sorting
            title: "Next Retry",
            dataIndex: "next_retry_at",
            valueType: "datetime",
        },
        {
            title: "Started",
            dataIndex: "started",
            valueType: "datetime",
            filterType: "date",
            sorter: true,
        },
        {
            title: "Completed",
            dataIndex: "completed",
            valueType: "datetime",
            filterType: "date",
            sorter: true,
        },
    ];

    return (
        <div
            style={{
                flex: 1,
                padding: isMobile ? "12px 10px" : 24,
                overflowY: "auto",
                boxSizing: "border-box",
            }}
        >
            <DownloadAddModal open={addModalOpen} setOpen={setAddModalOpen} />
            <DownloadDetailModal
                open={detailModalOpen}
                setOpen={setDetailModalOpen}
                selectedId={selectedId}
            />

            <RemoteTable
                title="Episode Downloads"
                subtitle="Monitor automated queue status, download jobs, and completion logs"
                columns={columns}
                fetchData={(params) => api.withErrorHandling().downloads().table(params)}
                extraToolbarActions={
                    <Button type="primary" icon={<PlusOutlined />} onClick={() => setAddModalOpen(true)}>
                        Add Download
                    </Button>
                }
                onRow={(record) => ({
                    onClick: () => {
                        setSelectedId(record.id);
                        setDetailModalOpen(true);
                    },
                })}
            />
        </div>
    );
}
