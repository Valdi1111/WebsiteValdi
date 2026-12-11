import React, { useCallback, useState } from "react";
import { Button, Grid, Tooltip } from "antd";
import { FolderOpenOutlined, PlusOutlined } from "@ant-design/icons";
import DownloadAddModal from "@AnimeBundle/components/downloads/DownloadAddModal";
import DownloadDetailModal from "@AnimeBundle/components/downloads/DownloadDetailModal";
import { DOWNLOAD_STATE_CATALOG } from "@AnimeBundle/components/downloads/downloadCatalogs";
import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { trackerTarget, useSeasonFolderDialog } from "@AnimeBundle/components/season-folders/SeasonFolderShortcut";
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

/**
 * The downloads, with their details and, for a download with a trigger tracker, the "Season folder..." row action:
 * it looks up the season folder of the anime of that tracker on click, then opens SeasonFolderModal to associate a
 * folder (none yet, the anime prefilled) or to edit the association.
 */
export default function DownloadsTable() {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;

    const [addModalOpen, setAddModalOpen] = useState(false);
    const [detailModalOpen, setDetailModalOpen] = useState(false);
    const [selectedId, setSelectedId] = useState(null);
    // RemoteTable has no reload handle: a new key remounts it (pagination and filters start over)
    const [tableVersion, setTableVersion] = useState(0);
    const api = useBackendApi();

    // A season folder change moves and renames the downloads of the anime: the rows shown are stale
    const reloadTable = useCallback(() => setTableVersion(version => version + 1), []);
    const seasonFolderDialog = useSeasonFolderDialog({ onApplied: reloadTable });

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
        {
            // Not a table field on the server: column visibility is keyed by dataIndex
            title: "Season Folder",
            dataIndex: "actions",
            align: "center",
            render: (_, record) => {
                const target = trackerTarget(record.tracker, record.tracker_id);
                if (!target) {
                    return null;
                }
                return (
                    <Tooltip title="Associate a folder with the anime of this download, or edit its association">
                        <Button
                            size="small"
                            icon={<FolderOpenOutlined />}
                            loading={seasonFolderDialog.checking === `download:${record.id}`}
                            onClick={event => {
                                // The row opens the details
                                event.stopPropagation();
                                seasonFolderDialog.checkAndOpen(target.tracker, target.tracker_id, `download:${record.id}`);
                            }}
                        >
                            Season folder...
                        </Button>
                    </Tooltip>
                );
            },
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
                onChanged={reloadTable}
            />
            {/* At page level, never inside a row: clicks in the dialog would bubble to the row (React portals) */}
            {seasonFolderDialog.dialog}

            <RemoteTable
                key={tableVersion}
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
