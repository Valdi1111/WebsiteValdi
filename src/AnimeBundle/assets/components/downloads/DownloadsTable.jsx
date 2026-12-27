import React, { useRef, useState } from "react";
import { Button, Dropdown, Grid, Space, Tag, Tooltip, Typography } from "antd";
import { CloseOutlined, DeleteOutlined, FolderOpenOutlined, MoreOutlined, PlusOutlined } from "@ant-design/icons";
import DownloadAddDrawer from "@AnimeBundle/components/downloads/DownloadAddDrawer";
import { useDetailDrawer } from "@AnimeBundle/components/detail/DetailDrawerContext";
import { useDownloadsLive } from "@AnimeBundle/components/downloads/live/DownloadsLiveContext";
import { DownloadProgressInline } from "@AnimeBundle/components/downloads/live/DownloadProgressView";
import useDownloadActions, { isCancellable } from "@AnimeBundle/components/downloads/useDownloadActions";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import useIsAnimeAdmin from "@AnimeBundle/components/useIsAnimeAdmin";
import { PendingOperationBanner, usePendingOperation } from "@AnimeBundle/components/season-folders/pendingOperation";
import {
    DOWNLOAD_FILE_STATUS_CATALOG,
    DOWNLOAD_REMOVED_TAG,
    DOWNLOAD_STATE_CATALOG,
    PROVIDER_CATALOG,
    TRACKER_TAG_CATALOG,
} from "@AnimeBundle/components/downloads/downloadCatalogs";
import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { trackerTarget, useSeasonFolderDialog } from "@AnimeBundle/components/season-folders/SeasonFolderShortcut";
import RemoteTable from "@CoreBundle/components/standard-table/RemoteTable.jsx";
import { formatDateTimeFromIso } from "@CoreBundle/format-utils";

const { useBreakpoint } = Grid;
const { Text } = Typography;

// File statuses worth a tag in the table: a file on disk ("present") or no file yet (null) shows nothing
const FILE_STATUS_TAGGED = ["missing", "partial", "unknown"];

/**
 * A text cut after some lines, whole in its tooltip
 */
function Clamped({ lines, title, style, children }) {
    return (
        <div
            title={title}
            style={{ display: "-webkit-box", WebkitLineClamp: lines, WebkitBoxOrient: "vertical", overflow: "hidden", wordBreak: "break-word", ...style }}
        >
            {children}
        </div>
    );
}

/**
 * What a row is about: the title of its trigger anime in the cached list, else the tracker and the id (an anime that is
 * no longer in the list), else its file (no trigger tracker)
 */
function animeName(record) {
    if (record.title) {
        return record.title;
    }
    return record.tracker
        ? `${TRACKER_CATALOG[record.tracker]?.label ?? record.tracker} #${record.tracker_id} (not in list)`
        : record.file ?? `Download #${record.id}`;
}

/**
 * The anime, on two lines at most, with the episode under it where the table has no room for its column
 */
function AnimeCell({ record, withEpisode }) {
    const name = animeName(record);
    return (
        <div style={withEpisode ? { width: 130 } : { minWidth: 160, maxWidth: "23vw" }}>
            <Clamped lines={2} title={name}>
                <Text type={record.title ? undefined : "secondary"}>{name}</Text>
            </Clamped>
            {withEpisode && <Text type="secondary" style={{ fontSize: 12 }}>Episode {record.episode ?? "?"}</Text>}
        </div>
    );
}

/**
 * The actions of a row: its season folder, and cancel or delete the download (useDownloadActions)
 */
function RowMenu({ record, seasonFolderDialog, onCancel, onDelete }) {
    const target = trackerTarget(record.tracker, record.tracker_id);
    const checkingRef = `download:${record.id}`;
    const name = `${animeName(record)} · Episode ${record.episode ?? "?"}`;
    const items = [
        target && {
            key: "season-folder",
            label: "Season folder...",
            icon: <FolderOpenOutlined />,
            onClick: () => seasonFolderDialog.checkAndOpen(target.tracker, target.tracker_id, checkingRef),
        },
        isCancellable(record.state, Boolean(record.next_retry_at)) && {
            key: "cancel",
            label: "Cancel download",
            icon: <CloseOutlined />,
            onClick: () => onCancel(record.id, name),
        },
        { key: "delete", label: "Delete", icon: <DeleteOutlined />, danger: true, onClick: () => onDelete(record, name) },
    ].filter(Boolean);
    return (
        // The row opens the details, and the clicks in the menu bubble to it too (React portals)
        <span onClick={event => event.stopPropagation()}>
            <Dropdown trigger={["click"]} menu={{ items }} destroyOnHidden>
                <Button
                    type="text"
                    size="small"
                    icon={<MoreOutlined />}
                    aria-label="More actions"
                    loading={seasonFolderDialog.checking === checkingRef}
                />
            </Dropdown>
        </span>
    );
}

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
 * State cell: the state tag, with the error and the pending retry in its tooltip, and for a completed download whose
 * file is not on disk (missing, partial, or unknown because the library is unreachable) a file status tag with its
 * own tooltip; a download marked as removed in the library check (its "removed_at") also gets a "Removed" tag, with
 * the meaning and the date of the mark in its tooltip. Each tag has its own tooltip: a tooltip on the whole cell
 * would cover them all. Under the tags, where a touch screen has no tooltip: when the automatic retry is due, and the
 * error on one line.
 *
 * A "downloading" row also shows its live progress under the tags (DownloadProgressInline, read from the progress
 * store for this row only, so a progress update re-renders this cell and nothing else), once a first progress came.
 */
function StateCell({ record }) {
    const state = DOWNLOAD_STATE_CATALOG[record.state];
    const stateTag = (
        <Tag color={state?.color} icon={state?.icon} style={{ marginInlineEnd: 0 }}>
            {state?.text ?? record.state ?? "-"}
        </Tag>
    );
    const tooltip = stateTooltip(record.state, record);
    const fileStatus = FILE_STATUS_TAGGED.includes(record.file_status) ? DOWNLOAD_FILE_STATUS_CATALOG[record.file_status] : null;

    return (
        <>
            <Space size={[6, 6]} wrap>
                {tooltip ? (
                    <Tooltip title={tooltip}>
                        <span style={{ display: "inline-block" }}>{stateTag}</span>
                    </Tooltip>
                ) : stateTag}
                {fileStatus && (
                    <Tooltip title={fileStatus.description}>
                        <Tag color={fileStatus.color} icon={fileStatus.icon} style={{ marginInlineEnd: 0 }}>{fileStatus.text}</Tag>
                    </Tooltip>
                )}
                {record.removed_at && (
                    <Tooltip
                        title={
                            <>
                                <div>{DOWNLOAD_REMOVED_TAG.description}</div>
                                <div>Marked on {formatDateTimeFromIso(record.removed_at)}.</div>
                            </>
                        }
                    >
                        <Tag color={DOWNLOAD_REMOVED_TAG.color} icon={DOWNLOAD_REMOVED_TAG.icon} style={{ marginInlineEnd: 0 }}>
                            {DOWNLOAD_REMOVED_TAG.text}
                        </Tag>
                    </Tooltip>
                )}
            </Space>
            {record.next_retry_at && (
                <Text type="secondary" style={{ display: "block", fontSize: 12, maxWidth: 210 }}>
                    Retry #{record.retry_index} at {formatDateTimeFromIso(record.next_retry_at)}
                </Text>
            )}
            {record.last_error && (
                <Clamped lines={1} title={record.last_error} style={{ maxWidth: 210, wordBreak: "break-all" }}>
                    <Text type="danger" style={{ fontSize: 12 }}>{record.last_error}</Text>
                </Clamped>
            )}
            {record.state === "downloading" && <DownloadProgressInline id={record.id} />}
        </>
    );
}

/**
 * The downloads: which episode of which anime, what happened to it and when. The columns shown first depend on the
 * screen, and the settings of the table add the others: provider (from 1600 px), tracker, attempts, id, and on a phone
 * the episode, which is under the title there.
 *
 * A row opens the download detail in the detail drawer. Its menu (admins only, RowMenu) cancels or deletes the download.
 * For a download with a trigger tracker, "Season folder..." looks up the season folder of the anime of that tracker on
 * click, then opens SeasonFolderModal to associate a folder (none yet, the anime prefilled) or to edit the association.
 * "Add Download" is for admins only too: it opens DownloadAddDrawer (preview, choice of the episodes, download), a new
 * drawer for each opening; closing it after a download was sent reloads the table.
 *
 * The State column also tells whether the file of a completed download is on disk (the row "file_status"): a tag
 * "File missing", "Partial" or "Library unreachable" when it is not, nothing when it is or when the download is not
 * completed. A download marked as removed in the library check (the row "removed_at") gets a "Removed" tag too.
 *
 * The table reloads after every library change (a season folder created, edited or deleted here or in a detail, a
 * recovery): files and episodes moved; and when the "Add Download" drawer closes after a download was sent (only this
 * table). These reloads remount it (page and filters start over). A retry or a provider switch does not remount it:
 * it keeps its page and filters. Above it, the banner of a season folder operation waiting for its recovery:
 * checked when the page opens, after a refused (409) retry or switch in the download detail, and when a season folder
 * operation fails.
 *
 * Live (DownloadsLiveProvider): the rows also reload by themselves after the "changed" updates of the downloads and
 * each time the live updates (re)connect (changesVersion, given to RemoteTable as its reloadSignal): a silent
 * reload that keeps the page, the filters and the sorter, without spinner, and keeps the rows shown if it fails (the
 * silent requests go without the API error toast). A retry, a provider switch, a cancellation or a deletion made here or
 * in a detail reloads them in the same way (downloadsVersion), without waiting for its "changed" update. "Downloading"
 * rows show their live progress in the State column (StateCell).
 */
export default function DownloadsTable() {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;

    // The "Add Download" drawer: {key}; a new key builds a new drawer, so each opening starts empty
    const [addDrawer, setAddDrawer] = useState(null);
    const [addDrawerOpen, setAddDrawerOpen] = useState(false);
    const addSequence = useRef(0);
    const openAddDrawer = () => {
        setAddDrawer({ key: ++addSequence.current });
        setAddDrawerOpen(true);
    };
    // Bumped when the drawer closes after a download was sent: part of the table key, it reloads the table
    const [savedVersion, setSavedVersion] = useState(0);
    const api = useBackendApi();
    const isAdmin = useIsAnimeAdmin();
    const { openDetail, libraryVersion, downloadsVersion, notifyLibraryChanged } = useDetailDrawer();
    const { changesVersion } = useDownloadsLive();
    const pendingOperation = usePendingOperation();
    const { confirmCancel, confirmDelete } = useDownloadActions();
    // The table reads which columns are hidden once, when it mounts: useBreakpoint does not know the screen yet then
    const [onPhone] = useState(() => window.innerWidth < 576);
    const [wideScreen] = useState(() => window.innerWidth >= 1600);

    // A season folder change moves and renames the downloads of the anime: every view of the library reloads
    const seasonFolderDialog = useSeasonFolderDialog({ onApplied: notifyLibraryChanged, onFailed: pendingOperation.reload });

    const columns = [
        {
            title: "Anime",
            dataIndex: "title",
            fixed: "left",
            filterType: "text",
            render: (_, record) => <AnimeCell record={record} withEpisode={onPhone} />,
        },
        {
            title: "Episode",
            dataIndex: "episode",
            filterType: "number",
            hidden: onPhone,
        },
        {
            title: "State",
            dataIndex: "state",
            valueType: "tags",
            filterType: "tags",
            tagCatalog: DOWNLOAD_STATE_CATALOG,
            // The tags (state, file status) are rendered here with their own tooltips; the catalog serves the filter
            render: (_, record) => <div style={onPhone ? { width: 170 } : undefined}><StateCell record={record} /></div>,
        },
        {
            title: "Completed",
            dataIndex: "completed",
            valueType: "datetime",
            filterType: "date",
            sorter: true,
        },
        {
            title: "Started",
            dataIndex: "started",
            valueType: "datetime",
            filterType: "date",
            sorter: true,
        },
        {
            title: "Folder",
            dataIndex: "folder",
            filterType: "text",
            // A film of the films library is tagged: the same path in the series library is another folder
            render: (value, record) => (
                <Clamped lines={2} title={value} style={{ minWidth: 140, maxWidth: "15vw" }}>
                    <LibraryTag library={record.library} />
                    {/* A long path goes to a new line after a slash */}
                    {value?.split("/").map((part, index) => <React.Fragment key={index}>{index > 0 && <>/<wbr /></>}{part}</React.Fragment>)}
                </Clamped>
            ),
        },
        {
            title: "Provider",
            dataIndex: "provider",
            valueType: "tags",
            filterType: "tags",
            tagCatalog: PROVIDER_CATALOG,
            hidden: !wideScreen,
        },
        {
            title: "Tracker",
            dataIndex: "tracker",
            valueType: "tags",
            filterType: "tags",
            tagCatalog: TRACKER_TAG_CATALOG,
            hidden: true,
        },
        {
            title: "Attempts",
            dataIndex: "attempts_count",
            align: "center",
            hidden: true,
        },
        {
            title: "ID",
            dataIndex: "id",
            sorter: true,
            // The latest first, also while the column is hidden
            defaultSortOrder: "descend",
            filterType: "number",
            filterOperators: ["eq", "gt", "lt"],
            hidden: true,
        },
        // Admins only: every action is an admin one. No title: not in the column settings
        isAdmin && {
            title: "",
            dataIndex: "actions",
            align: "center",
            render: (_, record) => (
                <RowMenu
                    record={record}
                    seasonFolderDialog={seasonFolderDialog}
                    onCancel={confirmCancel}
                    onDelete={confirmDelete}
                />
            ),
        },
    ].filter(Boolean);

    return (
        <div
            style={{
                flex: 1,
                padding: isMobile ? "12px 10px" : 24,
                overflowY: "auto",
                boxSizing: "border-box",
            }}
        >
            {addDrawer && (
                <DownloadAddDrawer
                    key={addDrawer.key}
                    open={addDrawerOpen}
                    setOpen={setAddDrawerOpen}
                    onSaved={() => setSavedVersion(version => version + 1)}
                />
            )}
            {/* At page level, never inside a row: clicks in the dialog would bubble to the row (React portals) */}
            {seasonFolderDialog.dialog}

            <PendingOperationBanner pendingOperation={pendingOperation} />

            <RemoteTable
                // A new key remounts it (pagination and filters start over), after a library change or a download
                // added here. The admin flag is part of it because the columns are read when the table mounts, and
                // the user (with the menu of the rows) may be loaded after it
                key={`${libraryVersion}-${savedVersion}-${isAdmin}`}
                // The live changes, and the actions on a download made here, reload it silently instead, keeping its page,
                // filters and sorter
                reloadSignal={`${changesVersion}-${downloadsVersion}`}
                title="Episode Downloads"
                subtitle="Monitor automated queue status, download jobs, and completion logs"
                columns={columns}
                // A silent reload (live change) shows no error toast: the rows shown stay
                fetchData={(params, options) => options?.silent
                    ? api.downloads().table(params)
                    : api.withErrorHandling().downloads().table(params)}
                extraToolbarActions={isAdmin ? (
                    <Button type="primary" icon={<PlusOutlined />} onClick={openAddDrawer}>
                        Add Download
                    </Button>
                ) : null}
                onRow={(record) => ({
                    onClick: () => openDetail({ type: "download", id: record.id }),
                })}
            />
        </div>
    );
}
import { LibraryTag } from "@AnimeBundle/components/libraryPaths";
