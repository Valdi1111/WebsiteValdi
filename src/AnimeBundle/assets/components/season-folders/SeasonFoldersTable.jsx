import React, { useCallback, useState } from "react";
import { Button, Grid } from "antd";
import { PlusOutlined } from "@ant-design/icons";
import SeasonFolderModal from "@AnimeBundle/components/season-folders/SeasonFolderModal";
import { formatOffset } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { PendingOperationBanner, usePendingOperation } from "@AnimeBundle/components/season-folders/pendingOperation";
import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { useDetailDrawer } from "@AnimeBundle/components/detail/DetailDrawerContext";
import { useTracker } from "@AnimeBundle/components/TrackerContext";
import useIsAnimeAdmin from "@AnimeBundle/components/useIsAnimeAdmin";
import RemoteTable from "@CoreBundle/components/standard-table/RemoteTable.jsx";
import TrackerSelector from "@AnimeBundle/components/TrackerSelector.jsx";

const { useBreakpoint } = Grid;

/**
 * The season folders of the tracker selected in the page. A row opens the season folder detail in the detail drawer
 * (for this tracker), where admins edit or delete it; "Add Folder" (admins only) opens SeasonFolderModal to create one.
 *
 * The table reloads after every library change (a season folder created, edited or deleted, here or in a detail, and
 * a recovery). Above it, the banner of a season folder operation left half done, with "Run recovery" for admins: it
 * is checked when the page opens, when the add dialog closes (its preview may have met such an operation), when the
 * detail drawer closes, after a failed operation and after every library change.
 */
export default function SeasonFoldersTable() {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;

    const { tracker } = useTracker();
    const [addModalOpen, setAddModalOpen] = useState(false);
    const api = useBackendApi();
    const isAdmin = useIsAnimeAdmin();
    const { openDetail, libraryVersion, notifyLibraryChanged } = useDetailDrawer();
    const pendingOperation = usePendingOperation();
    const reloadPending = pendingOperation.reload;

    // Checked again whenever the add dialog closes: a preview may have found an operation left for the recovery
    const setAddOpen = useCallback(open => {
        setAddModalOpen(open);
        if (!open) {
            reloadPending();
        }
    }, [reloadPending]);

    const columns = [
        {
            title: "ID",
            dataIndex: "id",
            fixed: "left",
            sorter: true,
            filterType: "number",
            filterOperators: ["eq", "gt", "lt"],
        },
        {
            title: "Title",
            dataIndex: "title",
            sorter: true,
            filterType: "text",
        },
        {
            title: "Folder",
            dataIndex: "folder",
            sorter: true,
            filterType: "text",
            // A folder of the films library is tagged: the same path in the series library is another folder
            render: (value, record) => <><LibraryTag library={record.library} />{value}</>,
        },
        {
            title: "Offset",
            dataIndex: "episode_offset",
            align: "center",
            sorter: true,
            filterType: "number",
            filterOperators: ["eq", "neq", "gt", "lt"],
            // A film has no offset
            render: (value, record) => record.library === FILMS_LIBRARY ? (record.parts ? "Film in parts" : "Film") : formatOffset(value),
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
            <SeasonFolderModal
                open={addModalOpen}
                setOpen={setAddOpen}
                onApplied={notifyLibraryChanged}
                onFailed={reloadPending}
            />

            <PendingOperationBanner pendingOperation={pendingOperation} />

            <RemoteTable
                // RemoteTable has no reload handle: a new key remounts it (pagination and filters start over)
                key={`${tracker}-${libraryVersion}`}
                title="Season Folders"
                subtitle="Local filesystem directory mappings for automated series organizing"
                columns={columns}
                fetchData={(params) => api.withErrorHandling().seasonFolders().table(tracker, params)}
                extraToolbarActions={
                    <div style={{ display: "flex", gap: 8, alignItems: "center" }}>
                        <TrackerSelector />
                        {isAdmin && (
                            <Button type="primary" icon={<PlusOutlined />} onClick={() => setAddOpen(true)}>
                                Add Folder
                            </Button>
                        )}
                    </div>
                }
                onRow={(record) => ({
                    onClick: () => openDetail({ type: "season_folder", tracker, id: record.id }),
                })}
            />
        </div>
    );
}
import { FILMS_LIBRARY, LibraryTag } from "@AnimeBundle/components/libraryPaths";
