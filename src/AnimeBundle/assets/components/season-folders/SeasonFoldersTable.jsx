import React, { useCallback, useState } from "react";
import { Button, Grid } from "antd";
import { PlusOutlined } from "@ant-design/icons";
import { MissingCount } from "@AnimeBundle/components/season-folders/MissingEpisodes";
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

// The only value of the filter on the "Missing" column: the folders with missing episodes
const MISSING_FILTER_CATALOG = { missing: { text: "Missing episodes", color: "orange" } };

/**
 * The season folders of the tracker selected in the page. A row opens the season folder detail in the detail drawer
 * (for this tracker), where admins edit or delete it; "Add Folder" (admins only) opens SeasonFolderModal to create one.
 *
 * The "Missing" column counts the episodes missing between the first and the last one of each folder, with a filter for
 * the folders that miss some. It comes from the downloads only (the table never reads the disk): the detail also looks
 * at the files. Nothing for a film.
 *
 * The table reloads after every library change (a season folder created, edited or deleted, here or in a detail, and
 * a recovery). Above it, the banner of a season folder operation left half done, with "Run recovery" for admins: it
 * is checked when the page opens, when the add dialog closes (its preview may have met such an operation), when the
 * detail drawer closes, after a failed operation and after every library change. A download changed from a detail (a
 * retry, "Download missing") reloads it silently, keeping its page and filters: only the missing episodes may differ.
 */
export default function SeasonFoldersTable() {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;

    const { tracker } = useTracker();
    const [addModalOpen, setAddModalOpen] = useState(false);
    const api = useBackendApi();
    const isAdmin = useIsAnimeAdmin();
    const { openDetail, libraryVersion, downloadsVersion, notifyLibraryChanged } = useDetailDrawer();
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
        {
            title: "Missing",
            dataIndex: "missing",
            align: "center",
            filterType: "tags",
            tagCatalog: MISSING_FILTER_CATALOG,
            render: missing => <MissingCount missing={missing} />,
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
                reloadSignal={downloadsVersion}
                // A silent reload shows no error toast: the rows shown stay
                fetchData={(params, options) => options?.silent
                    ? api.seasonFolders().table(tracker, params)
                    : api.withErrorHandling().seasonFolders().table(tracker, params)}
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
