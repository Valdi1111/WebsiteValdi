import { DOWNLOAD_STATE_CATALOG } from "@AnimeBundle/components/downloads/downloadCatalogs";
import { FILMS_LIBRARY, libraryPath, placeDiffers } from "@AnimeBundle/components/libraryPaths";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { formatBytes } from "@CoreBundle/format-utils";
import {
    CheckCircleOutlined,
    CheckOutlined,
    CloseCircleOutlined,
    DatabaseOutlined,
    EditOutlined,
    ExclamationCircleFilled,
    ExclamationCircleOutlined,
    ExportOutlined,
    FolderAddOutlined,
    FolderOutlined,
    HourglassOutlined,
    MinusCircleOutlined,
    ReloadOutlined,
    SwapOutlined,
    SyncOutlined,
} from "@ant-design/icons";
import { Alert, App, Button, Drawer, Empty, Space, Spin, Switch, Table, Tag, Tooltip, Typography, theme } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * Shared pieces of the season folder dialogs (create/edit and delete): catalogs, the folder helpers, the preview
 * hook, the apply flow and the preview panel. A season folder operation moves and renames real files (and creates
 * the folders it needs), so the dialogs show the server plan as it is and execute exactly that plan (its
 * fingerprint), never something computed on the page.
 */

/**
 * What happens to one download (the "action" of a plan row)
 */
export const REORGANIZATION_ACTION_CATALOG = {
    none: {
        text: "Unchanged",
        color: "default",
        icon: <CheckOutlined />,
        description: "Already in the right folder with the right name: nothing changes.",
    },
    move: {
        text: "Move",
        color: "blue",
        icon: <ExportOutlined />,
        description: "The file moves to another folder, same name.",
    },
    rename: {
        text: "Rename",
        color: "cyan",
        icon: <EditOutlined />,
        description: "The file is renamed in the same folder.",
    },
    move_rename: {
        text: "Move + rename",
        color: "purple",
        icon: <SwapOutlined />,
        description: "The file moves to another folder and is renamed.",
    },
    db_only: {
        text: "Record only",
        color: "gold",
        icon: <DatabaseOutlined />,
        description: "No file on disk (queued, failed, waiting for its link, or missing): only the record changes, and a later download lands directly in the new place.",
    },
};

/**
 * Where the file of a download is now (the "source_status" of a plan row)
 */
export const SOURCE_STATUS_CATALOG = {
    present: {
        text: "On disk",
        color: "success",
        icon: <CheckCircleOutlined />,
        description: "The file is on disk.",
    },
    partial: {
        text: "Partial",
        color: "warning",
        icon: <HourglassOutlined />,
        description: "Only the partial download (.part) is on disk: it travels with the download.",
    },
    missing: {
        text: "Missing",
        color: "error",
        icon: <CloseCircleOutlined />,
        description: "The file is not on disk.",
    },
    no_file: {
        text: "No file yet",
        color: "default",
        icon: <MinusCircleOutlined />,
        description: "Not downloaded yet: there is no file name.",
    },
    running: {
        text: "Downloading",
        color: "processing",
        icon: <SyncOutlined spin />,
        description: "Being downloaded right now.",
    },
};

/**
 * Kinds of season folder operation (the "kind" of a plan request and of a journal operation)
 */
export const REORGANIZATION_KIND_CATALOG = {
    create: { text: "Creation" },
    edit: { text: "Edit" },
    delete_keep: { text: "Deletion (files left where they are)" },
    delete_temp: { text: "Deletion (files moved back to temp)" },
};

/**
 * Offset with its sign: "+12", "-1", "0"
 */
export function formatOffset(offset) {
    if (offset === null || offset === undefined) {
        return "-";
    }
    return offset > 0 ? `+${offset}` : `${offset}`;
}

/**
 * Readable message of a failed request: the violations of a 422, otherwise the "detail" of the answer
 */
export function errorDetail(err, fallback = "The request failed.") {
    const data = err?.response?.data;
    if (Array.isArray(data?.violations) && data.violations.length > 0) {
        return data.violations
            .map(v => v.propertyPath ? `${v.propertyPath}: ${v.title ?? v.message}` : (v.title ?? v.message))
            .join(" ");
    }
    if (data?.detail) {
        return data.detail;
    }
    if (err?.request && !err?.response) {
        return "The server could not be reached.";
    }
    return err?.message ?? fallback;
}

/**
 * Folder as the server stores it (SeasonFolderReorganizer::normalizeFolder: Path::canonicalize of "/" + the trimmed
 * folder): "Show/Stagione 1/" -> "/Show/Stagione 1", "" -> "/". Like the server on Linux, "." segments are dropped and
 * ".." goes up ("/Show/../Other" -> "/Other", never above the root); a backslash stays part of the name (the server
 * refuses it in a folder to create); the segments are not trimmed.
 */
export function normalizeFolder(folder) {
    const segments = [];
    // PHP's trim(): only ASCII whitespace and NUL (String.trim() would also drop non-breaking and other spaces)
    for (const segment of String(folder ?? "").replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, "").split("/")) {
        if (segment === "" || segment === ".") {
            continue;
        }
        if (segment === "..") {
            segments.pop();
        } else {
            segments.push(segment);
        }
    }
    return `/${segments.join("/")}`;
}

/**
 * Parent of the season folder, where the ".plexmatch" goes: "/Show/Stagione 2" -> "/Show", "/Show" -> "/"
 */
export function seriesFolderOf(folder) {
    const normalized = normalizeFolder(folder);
    const slash = normalized.lastIndexOf("/");
    return slash <= 0 ? "/" : normalized.slice(0, slash);
}

/**
 * Plan warnings about the folders a create/edit creates (ReorganizationIssue on the server). "folder_case" (a new
 * folder differs only by case from an existing one) stays in the generic list of warnings; the two below are shown
 * by the "Will be created" block instead.
 */
const FOLDER_CREATED = "folder_created";
const SERIES_FOLDER_CREATED = "series_folder_created";

/**
 * The folders a create/edit plan creates, and the new series folder among them.
 *
 * - folders: plan.folders_to_create, top-down ("/Show" before "/Show/Stagione 1"); [] when the target folder exists,
 *   for deletions, and for answers without the key;
 * - seriesWarning: the "series_folder_created" warning, or null. The series folder itself is new: it may be a typo,
 *   or another spelling of a series that already has a folder;
 * - seriesFolder: that new series folder (the parent of the season folder), when it is in the list, otherwise null.
 *
 * @param {ReorganizationPlan} plan
 * @return {{folders: string[], seriesWarning: ?ReorganizationIssue, seriesFolder: ?string}}
 */
export function plannedFolders(plan) {
    const folders = plan.folders_to_create ?? [];
    const seriesWarning = plan.warnings.find(issue => issue.code === SERIES_FOLDER_CREATED) ?? null;
    const parent = seriesWarning && plan.request?.folder ? seriesFolderOf(plan.request.folder) : null;
    return { folders, seriesWarning, seriesFolder: parent !== null && folders.includes(parent) ? parent : null };
}

// Null-safe comparisons of a row's current and target values (a value may be null, e.g. no file name yet); another
// library is another place, even with the same folder
const folderChanges = row => placeDiffers(row.current_library, row.current_folder, row.target_library, row.target_folder);
const fileMoves = file => placeDiffers(file.source_library, file.source_folder, file.target_library, file.target_folder) || file.source_name !== file.target_name;
const fileChanges = row => (row.current_file ?? "") !== (row.target_file ?? "");
const episodeChanges = row => (row.current_episode ?? "") !== (row.target_episode ?? "");

/**
 * Whether a row is worth showing by default: the server says something changes ("none" means nothing does), or it
 * has errors or warnings
 */
function rowNeedsAttention(row) {
    return row.action !== "none" || row.errors.length > 0 || row.warnings.length > 0;
}

/**
 * Loads the server preview of `request`, debounced, and keeps the one shown tied to the inputs it was computed for.
 *
 * @param {Object|null} request body of the preview, null while the inputs are incomplete (nothing is loaded)
 * @param {string} scope what the request applies to (tracker, association): part of the key, never sent
 * @param {(request: Object) => Promise} fetchPreview the preview call, without error handling: errors are shown inline
 * @param {number} delay debounce in milliseconds
 */
export function useReorganizationPreview(request, scope, fetchPreview, delay = 400) {
    const requestKey = request === null ? null : JSON.stringify([scope, request]);
    // {key, request, plan}: the plan and the exact inputs it was computed for
    const [shown, setShown] = React.useState(null);
    // {key, message}
    const [error, setError] = React.useState(null);
    const [loading, setLoading] = React.useState(false);
    const [reloadToken, setReloadToken] = React.useState(0);

    // Only the answer of the latest request is kept: a late answer never replaces a newer one
    const sequence = React.useRef(0);
    const fetchRef = React.useRef(fetchPreview);
    fetchRef.current = fetchPreview;

    React.useEffect(() => {
        const id = ++sequence.current;
        if (requestKey === null) {
            setLoading(false);
            return undefined;
        }
        setLoading(true);
        const sent = JSON.parse(requestKey)[1];
        const timer = setTimeout(() => {
            fetchRef.current(sent)
                .then(res => {
                    if (id === sequence.current) {
                        setShown({ key: requestKey, request: sent, plan: res.data });
                        setError(null);
                    }
                })
                .catch(err => {
                    if (id === sequence.current) {
                        // Without a valid preview nothing can be applied
                        setShown(null);
                        setError({ key: requestKey, message: errorDetail(err, "The preview could not be loaded.") });
                    }
                })
                .finally(() => {
                    if (id === sequence.current) {
                        setLoading(false);
                    }
                });
        }, delay);
        return () => clearTimeout(timer);
    }, [requestKey, delay, reloadToken]);

    // A preview answered by a refused execution (409): it replaces the one shown, for the inputs that were sent
    const replace = React.useCallback((key, sentRequest, plan) => {
        sequence.current++;
        setLoading(false);
        setShown({ key, request: sentRequest, plan });
        setError(null);
    }, []);

    const reload = React.useCallback(() => setReloadToken(token => token + 1), []);

    const reset = React.useCallback(() => {
        sequence.current++;
        setShown(null);
        setError(null);
        setLoading(false);
    }, []);

    // The shown preview matches the current inputs: anything else is stale and cannot be applied
    const fresh = requestKey !== null && shown?.key === requestKey;

    return {
        requestKey,
        shown,
        plan: shown?.plan ?? null,
        error: error?.key === requestKey ? error.message : null,
        loading,
        fresh,
        canApply: fresh && !loading && shown.plan.can_apply === true,
        replace,
        reload,
        reset,
    };
}

/**
 * Apply flow shared by the dialogs: a confirmation with the summary of the shown preview, then the execution with
 * its fingerprint. A 409 with a new preview replaces the shown one; every failure also stays written in the dialog.
 *
 * @param preview the useReorganizationPreview() result
 * @param {(body: Object) => Promise} execute the execution call (with a loading message), body = previewed inputs + fingerprint
 * @param {Object} options confirmTitle, okText, okDanger, onApplied(plan), onFailed(err), and messageKey/successText:
 *        the success message of the execution (same key as its loading message), completed with what was moved, the
 *        number of folders created and the .plexmatch written (season folder plans only: leave messageKey null for
 *        other plans). confirmContent(plan) renders the summary of the confirmation; by default the summary of a
 *        season folder plan. The hook works for any plan with a "fingerprint" and "can_apply" (the library check
 *        fixes use it with their own summary).
 */
export function useReorganizationApply(preview, execute, {
    confirmTitle,
    confirmContent = null,
    okText = "Apply",
    okDanger = false,
    messageKey = null,
    successText = "Done",
    onApplied,
    onFailed,
}) {
    const { modal, message } = App.useApp();
    const [applying, setApplying] = React.useState(false);
    // {key, message}
    const [applyError, setApplyError] = React.useState(null);

    const apply = React.useCallback(() => {
        if (!preview.canApply) {
            return;
        }
        // Snapshot of what is shown now: the confirmation and the execution refer to exactly this preview
        const { key, request, plan } = preview.shown;
        modal.confirm({
            icon: <ExclamationCircleFilled />,
            title: confirmTitle,
            width: 560,
            content: confirmContent ? confirmContent(plan) : <PlanConfirmSummary plan={plan} />,
            okText,
            okButtonProps: { danger: okDanger },
            onOk: () => {
                setApplying(true);
                setApplyError(null);
                return execute({ ...request, fingerprint: plan.fingerprint })
                    // Two handlers, not then/catch: an exception after a success must not be reported as a failure
                    .then(res => {
                        if (messageKey) {
                            const files = res.data?.summary?.files ?? 0;
                            const folders = res.data?.folders_to_create?.length ?? 0;
                            const created = folders > 0 ? ` ${folders} folder(s) created.` : "";
                            const plexmatch = PLEXMATCH_DONE_TEXT[res.data?.plexmatch?.action] ?? "";
                            message.open({
                                key: messageKey,
                                type: "success",
                                content: `${successText}: ${files === 0 ? "no file was moved" : `${files} file(s) moved or renamed`}.${created}${plexmatch}`,
                                duration: 5,
                            });
                        }
                        onApplied?.(res.data);
                    }, err => {
                        const conflictPreview = err?.response?.data?.preview;
                        if (conflictPreview) {
                            preview.replace(key, request, conflictPreview);
                        } else {
                            // Busy library, operation left for the recovery, failed move: the shown preview may be
                            // out of date, so it is loaded again (a pending operation then disables Apply)
                            preview.reload();
                        }
                        setApplyError({ key, message: errorDetail(err, "The operation failed.") });
                        onFailed?.(err);
                    })
                    .finally(() => setApplying(false));
            },
        });
    }, [preview, execute, modal, message, confirmTitle, confirmContent, okText, okDanger, messageKey, successText, onApplied, onFailed]);

    const clearApplyError = React.useCallback(() => setApplyError(null), []);

    return {
        apply,
        applying,
        applyError: applyError?.key === preview.requestKey ? applyError.message : null,
        clearApplyError,
    };
}

/**
 * One line describing the operation: where the files go and with which offset
 */
export function describeOperation(plan) {
    const { request, current } = plan;
    const film = request.library === FILMS_LIBRARY;
    // A film: no offset, maybe in parts
    const how = film ? (request.parts ? "a film in parts" : "a film") : `offset ${formatOffset(request.offset)}`;
    switch (request.kind) {
        case "create":
            return film
                ? `New film folder ${libraryPath(request.library, normalizeFolder(request.folder))}, ${how}.`
                : `New season folder ${normalizeFolder(request.folder)}, ${how}.`;
        case "edit": {
            const target = libraryPath(request.library, normalizeFolder(request.folder));
            const now = current ? libraryPath(current.library, current.folder) : "?";
            const folder = now === target
                ? `Folder ${target} (unchanged)`
                : `Folder ${now} → ${target}`;
            if (film || current?.library === FILMS_LIBRARY) {
                const before = current?.library === FILMS_LIBRARY ? (current.parts ? "a film in parts" : "a film") : `offset ${formatOffset(current?.offset)}`;
                return `${folder}, ${before === how ? `${how} (unchanged)` : `${before} → ${how}`}.`;
            }
            const offset = current?.offset === request.offset
                ? `offset ${formatOffset(request.offset)} (unchanged)`
                : `offset ${formatOffset(current?.offset)} → ${formatOffset(request.offset)}`;
            return `${folder}, ${offset}.`;
        }
        case "delete_keep":
            return `The season folder ${libraryPath(current?.library, current?.folder ?? "")} is removed. The files stay where they are, with their current names.`;
        case "delete_temp":
            return `The season folder ${libraryPath(current?.library, current?.folder ?? "")} is removed. The files go back to the temp folder with the provider names (offset 0).`;
        default:
            return REORGANIZATION_KIND_CATALOG[request.kind]?.text ?? request.kind;
    }
}

/**
 * Counters of a plan, for the summary tags and the confirmation
 */
function planCounters(plan) {
    const s = plan.summary;
    return [
        { key: "move", label: "Move", done: "moved", count: s.move, color: REORGANIZATION_ACTION_CATALOG.move.color },
        { key: "rename", label: "Rename", done: "renamed", count: s.rename, color: REORGANIZATION_ACTION_CATALOG.rename.color },
        { key: "move_rename", label: "Move + rename", done: "moved and renamed", count: s.move_rename, color: REORGANIZATION_ACTION_CATALOG.move_rename.color },
        { key: "db_only", label: "Record only", done: "record only", count: s.db_only, color: REORGANIZATION_ACTION_CATALOG.db_only.color },
        { key: "none", label: "Unchanged", done: "unchanged", count: s.none, color: "default" },
    ];
}

/**
 * Suffix of the success message when the series ".plexmatch" was written (plan.plexmatch.action)
 */
const PLEXMATCH_DONE_TEXT = {
    create: " The .plexmatch of the series was created.",
    replace: " The .plexmatch of the series was replaced.",
};

const noDownloadsText = plan => (plan.unowned_files ?? []).some(file => file.selected)
    ? "The anime has no downloads."
    : "The anime has no downloads: only the season folder changes.";

/**
 * Summary shown in the confirmation before executing: the operation, the counters, the folders it creates (a new
 * series folder in red: the last chance to notice a typo), the files without a record that move or stay, the
 * ".plexmatch" written, and the warnings count.
 */
function PlanConfirmSummary({ plan }) {
    const s = plan.summary;
    const counters = planCounters(plan).filter(c => c.count > 0);
    // Null for deletions: they never touch the ".plexmatch"
    const plexmatch = plan.plexmatch ?? null;
    const replacesPlexmatch = plexmatch?.action === "replace";
    const created = plannedFolders(plan);
    const unowned = plan.unowned_files ?? [];
    return (
        <Space orientation="vertical" size={4} style={{ width: "100%" }}>
            <Text>{describeOperation(plan)}</Text>
            <Text>
                {s.downloads === 0
                    ? noDownloadsText(plan)
                    : `${s.downloads} download(s): ${counters.map(c => `${c.count} ${c.done}`).join(", ")}.`}
            </Text>
            <Text strong>
                {s.files === 0 ? "No file is moved or renamed on disk." : `${s.files} file(s) are moved or renamed on disk.`}
            </Text>
            {unowned.length > 0 && (
                <Text style={breakAll}>
                    Files without a record in {libraryPath(unowned[0].source_library, unowned[0].source_folder)}:{" "}
                    {s.unowned_files} of them included above, {unowned.length - s.unowned_files} left as they are.
                </Text>
            )}
            {created.folders.length > 0 && (
                <div>
                    <Text>
                        {created.folders.length === 1
                            ? "This folder is created:"
                            : `These ${created.folders.length} folders are created:`}
                    </Text>
                    {created.folders.map(folder => (
                        <div key={folder} style={{ ...breakAll, paddingInlineStart: 8 }}>
                            {folder === created.seriesFolder ? (
                                <Text strong type="danger">
                                    <Text code>{folder}</Text> is a new series folder: if the series already has a
                                    folder (with another spelling), cancel and choose that one.
                                </Text>
                            ) : (
                                <Text code>{libraryPath(plan.request?.library, folder)}</Text>
                            )}
                        </div>
                    ))}
                </div>
            )}
            {plexmatch?.action === "create" && (
                <Text>
                    The .plexmatch of the series is created: <Text code>{plexmatch.path}</Text> with{" "}
                    <Text code>{(plexmatch.proposed ?? "").trim()}</Text>.
                </Text>
            )}
            {replacesPlexmatch && (
                <Text strong type="danger">
                    The existing <Text code>{plexmatch.path}</Text> is overwritten with{" "}
                    <Text code>{(plexmatch.proposed ?? "").trim()}</Text>.
                </Text>
            )}
            {s.warnings > 0 && (
                <Text type="warning">{s.warnings} warning(s): check them in the preview.</Text>
            )}
            {s.files > 0 && (
                <Text type="secondary">
                    {replacesPlexmatch ? "Apart from the .plexmatch, nothing is overwritten." : "Nothing is overwritten."}
                    {" "}If a file cannot be moved, the operation is undone, or left for the recovery, which completes
                    or undoes it.
                </Text>
            )}
        </Space>
    );
}

/**
 * The errors (red) and the warnings (orange) of a row, one message per line
 */
export function IssueLines({ errors, warnings }) {
    return (
        <>
            {errors.map((issue, index) => (
                <div key={`e${index}`}>
                    <Text type="danger"><CloseCircleOutlined /> {issue.message}</Text>
                </div>
            ))}
            {warnings.map((issue, index) => (
                <div key={`w${index}`}>
                    <Text type="warning"><ExclamationCircleOutlined /> {issue.message}</Text>
                </div>
            ))}
        </>
    );
}

/**
 * The tag of a catalog value (text, color, icon), with the description of the value in its tooltip when it has one;
 * the raw value when the catalog does not know it. Also used by the detail drawer for its state tags.
 *
 * @param {Object} catalog e.g. DOWNLOAD_STATE_CATALOG
 * @param {?string} value
 * @param {?string} [color] the color when the catalog value has none (e.g. the media types, all cyan)
 * @param {Object} [style]
 */
export function CatalogTag({ catalog, value, color = undefined, style = undefined }) {
    const config = catalog[value];
    const tag = <Tag color={config?.color ?? color} icon={config?.icon} style={style}>{config?.text ?? value}</Tag>;
    return config?.description ? <Tooltip title={config.description}>{tag}</Tooltip> : tag;
}

const breakAll = { wordBreak: "break-all" };

/**
 * Every file of a download on disk (the episode and its ".part"/".ytdl" companions) and where it goes
 */
function RowFiles({ files }) {
    return (
        <div style={{ paddingInlineStart: 8 }}>
            {files.map((file, index) => {
                const moves = fileMoves(file);
                return (
                    <div key={index} style={breakAll}>
                        <Text code>{libraryPath(file.source_library, file.source_folder, file.source_name)}</Text>
                        {moves
                            ? <> → <Text code mark>{libraryPath(file.target_library, file.target_folder, file.target_name)}</Text></>
                            : <Text type="secondary"> stays where it is</Text>}
                        <Text type="secondary"> ({formatBytes(file.size)})</Text>
                    </div>
                );
            })}
        </div>
    );
}

/**
 * The video files without a record in the folder an edit leaves (plan.unowned_files): the ticked ones move and are
 * renumbered with the season. The server ticks the ones of the anime until the user changes a tick; a file it left out
 * because it cannot move says why, and blocks the operation once the user ticks it.
 *
 * @param {ReorganizationUnownedFile[]} files
 * @param {?string[]} chosen the names the user ticked, null while the server decides
 * @param {(names: string[]) => void} onChange
 */
function UnownedFilesTable({ files, chosen, onChange }) {
    const selected = chosen ?? files.filter(file => file.selected).map(file => file.source_name);

    const columns = [
        {
            title: <Tooltip title="Episode number in the file name → number after the operation">Episode</Tooltip>,
            dataIndex: "episode",
            width: 120,
            render: (episode, file) => (
                <>
                    <Text>{episode ?? "-"}</Text>
                    {file.selected && file.target_episode !== null && (
                        <>{" → "}<Text strong mark={file.target_episode !== episode}>{file.target_episode}</Text></>
                    )}
                </>
            ),
        },
        {
            title: "Current file",
            dataIndex: "source_name",
            render: (name, file) => (
                <span style={breakAll}>{name} <Text type="secondary">({formatBytes(file.size)})</Text></span>
            ),
        },
        {
            title: "Target",
            dataIndex: "target_name",
            render: (name, file) => file.selected ? (
                <>
                    <div style={breakAll}><Text mark={name !== file.source_name}>{name}</Text></div>
                    <div style={breakAll}>
                        <Text type="secondary" mark={placeDiffers(file.source_library, file.source_folder, file.target_library, file.target_folder)} style={{ fontSize: 12 }}>
                            <FolderOutlined /> {libraryPath(file.target_library, file.target_folder)}
                        </Text>
                    </div>
                </>
            ) : <Text type="secondary">Stays as it is</Text>,
        },
        {
            title: "Issues",
            key: "issues",
            width: 260,
            render: (_, file) => <IssueLines errors={file.errors} warnings={file.warnings} />,
        },
    ];

    return (
        <div>
            <div style={{ marginBottom: 8 }}>
                <Text strong style={breakAll}>Files without a record in {libraryPath(files[0].source_library, files[0].source_folder)}</Text>
                <div>
                    <Text type="secondary">
                        No download points to these files: they may have been put there by hand. The ticked ones move and
                        are renumbered with the season, the others stay as they are.
                    </Text>
                </div>
            </div>
            <Table
                size="small"
                rowKey="source_name"
                columns={columns}
                dataSource={files}
                scroll={{ x: 800 }}
                pagination={files.length > 10 ? { pageSize: 10, size: "small", showSizeChanger: false } : false}
                rowSelection={{
                    selectedRowKeys: selected,
                    onChange,
                    getCheckboxProps: file => ({ disabled: !file.selectable }),
                }}
            />
        </div>
    );
}

/**
 * One row per download of the plan. By default only the rows that change or have problems are listed.
 *
 * @param {string} emptyText shown when the anime has no downloads
 */
export function ReorganizationRowsTable({ rows, emptyText }) {
    const [showAll, setShowAll] = React.useState(false);
    const { token } = theme.useToken();

    const attentionCount = React.useMemo(() => rows.filter(rowNeedsAttention).length, [rows]);
    const visible = showAll ? rows : rows.filter(rowNeedsAttention);

    const columns = [
        {
            title: "Download",
            dataIndex: "download_id",
            width: 130,
            render: (id, row) => {
                const state = DOWNLOAD_STATE_CATALOG[row.state];
                return (
                    <>
                        <div><Text>#{id}</Text></div>
                        <Tag color={state?.color} icon={state?.icon} style={{ marginInlineEnd: 0 }}>{state?.text ?? row.state}</Tag>
                    </>
                );
            },
        },
        {
            title: <Tooltip title="Episode on the provider page → episode after the offset">Episode</Tooltip>,
            dataIndex: "target_episode",
            width: 120,
            render: (_, row) => (
                <>
                    <div>
                        <Text>{row.original_episode ?? "?"}</Text>
                        {" → "}
                        <Text strong mark={episodeChanges(row)}>{row.target_episode ?? "-"}</Text>
                    </div>
                    {episodeChanges(row) && (
                        <Text type="secondary" style={{ fontSize: 12 }}>now {row.current_episode ?? "-"}</Text>
                    )}
                </>
            ),
        },
        {
            title: "Current file",
            dataIndex: "current_file",
            render: (_, row) => (
                <>
                    <div style={breakAll}>
                        {row.current_file ?? <Text type="secondary">No file name yet</Text>}
                    </div>
                    <div style={breakAll}>
                        <Text type="secondary" style={{ fontSize: 12 }}><FolderOutlined /> {row.current_folder === null || row.current_folder === undefined ? "-" : libraryPath(row.current_library, row.current_folder)}</Text>
                    </div>
                    <CatalogTag catalog={SOURCE_STATUS_CATALOG} value={row.source_status} />
                </>
            ),
        },
        {
            title: "Target",
            dataIndex: "target_file",
            render: (_, row) => (
                <>
                    <div style={breakAll}>
                        {row.target_file === null
                            ? <Text type="secondary">No file name yet</Text>
                            : <Text mark={fileChanges(row)}>{row.target_file}</Text>}
                    </div>
                    <div style={breakAll}>
                        <Text type="secondary" mark={folderChanges(row)} style={{ fontSize: 12 }}>
                            <FolderOutlined /> {libraryPath(row.target_library, row.target_folder)}
                        </Text>
                    </div>
                </>
            ),
        },
        {
            title: "Action",
            dataIndex: "action",
            width: 140,
            render: (action, row) => {
                const moving = row.files.filter(fileMoves).length;
                return (
                    <>
                        <CatalogTag catalog={REORGANIZATION_ACTION_CATALOG} value={action} />
                        {moving > 1 && (
                            <div><Text type="secondary" style={{ fontSize: 12 }}>{moving} files (expand)</Text></div>
                        )}
                    </>
                );
            },
        },
        {
            title: "Issues",
            key: "issues",
            width: 260,
            render: (_, row) => <IssueLines errors={row.errors} warnings={row.warnings} />,
        },
    ];

    if (rows.length === 0) {
        return <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description={emptyText} />;
    }

    return (
        <>
            <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8, flexWrap: "wrap", marginBottom: 8 }}>
                <Text type="secondary">
                    {attentionCount === 0
                        ? `Nothing is moved or renamed: all ${rows.length} download(s) stay as they are.`
                        : `${attentionCount} of ${rows.length} download(s) change or need attention.`}
                </Text>
                {attentionCount < rows.length && (
                    <Space size={6}>
                        <Switch size="small" checked={showAll} onChange={setShowAll} />
                        <Text>Show unchanged downloads ({rows.length - attentionCount})</Text>
                    </Space>
                )}
            </div>
            {visible.length > 0 && (
                <Table
                    size="small"
                    rowKey="download_id"
                    columns={columns}
                    dataSource={visible}
                    scroll={{ x: 1100 }}
                    pagination={visible.length > 50 ? { pageSize: 50, size: "small", showSizeChanger: false } : false}
                    expandable={{
                        expandedRowRender: row => <RowFiles files={row.files} />,
                        rowExpandable: row => row.files.length > 0,
                    }}
                    onRow={row => ({
                        // Errors in red, rows whose folder or name changes in blue
                        style: row.errors.length > 0
                            ? { background: token.colorErrorBg }
                            : (folderChanges(row) || fileChanges(row))
                                ? { background: token.colorInfoBg }
                                : undefined,
                    })}
                />
            )}
        </>
    );
}

/**
 * The folders a create/edit creates (plan.folders_to_create), above the rows: a path that does not exist is created
 * with every missing parent, so a typo becomes a new folder instead of an error. Each folder is listed top-down; a
 * new series folder is tagged "New series folder", with the server warning about it, since it may be another
 * spelling of a series that already has a folder. Nothing is rendered when the plan creates no folder.
 *
 * @param {ReorganizationPlan} plan
 */
function FoldersToCreateAlert({ plan }) {
    const { folders, seriesWarning, seriesFolder } = plannedFolders(plan);
    if (folders.length === 0) {
        return null;
    }
    return (
        <Alert
            type="warning"
            showIcon
            icon={<FolderAddOutlined />}
            title={folders.length === 1 ? "Will be created: 1 folder" : `Will be created: ${folders.length} folders`}
            description={
                <>
                    {folders.map(folder => (
                        <div key={folder} style={breakAll}>
                            <Text code type={folder === seriesFolder ? "danger" : undefined}>{libraryPath(plan.request?.library, folder)}</Text>
                            {folder === seriesFolder && <Tag color="error" style={{ marginInlineStart: 4 }}>New series folder</Tag>}
                        </div>
                    ))}
                    {seriesWarning && (
                        <div style={{ marginTop: 4 }}>
                            <Text type="danger">{seriesWarning.message}</Text>
                        </div>
                    )}
                </>
            }
        />
    );
}

/**
 * The preview panel of a dialog: what the operation does, the counters, the errors, the folders the operation
 * creates (FoldersToCreateAlert), the other warnings, the files without a record (UnownedFilesTable), and the rows. The "folder_created" and
 * "series_folder_created" warnings are shown by the folders block only, not repeated in the list of warnings (they
 * still count in the "Warnings" tag).
 *
 * @param preview the useReorganizationPreview() result
 * @param {string|null} applyError message of the last failed execution of these inputs
 * @param {() => void} onDismissApplyError called when the user reloads the preview: the failure belongs to the
 *        preview it was shown with
 * @param {string} incompleteText shown while the inputs are incomplete
 * @param {?string[]} unownedFiles the files without a record the user ticked, null while the server decides (edit only)
 * @param {(names: string[]) => void} [onUnownedFilesChange]
 */
export function ReorganizationPreview({ preview, applyError = null, onDismissApplyError, incompleteText, unownedFiles = null, onUnownedFilesChange }) {
    const { requestKey, plan, error, loading, fresh } = preview;
    const reload = () => {
        onDismissApplyError?.();
        preview.reload();
    };

    if (requestKey === null) {
        return <Alert type="info" showIcon title={incompleteText} />;
    }

    const reloadButton = (
        <Button size="small" icon={<ReloadOutlined />} onClick={reload} disabled={loading}>
            Reload preview
        </Button>
    );

    if (error !== null) {
        return (
            <Space orientation="vertical" style={{ width: "100%" }}>
                {applyError && <Alert type="error" showIcon title="The operation failed" description={applyError} />}
                <Alert type="error" showIcon title="The preview could not be loaded" description={error} action={reloadButton} />
            </Space>
        );
    }

    if (plan === null) {
        return (
            <Spin spinning>
                <div style={{ minHeight: 120 }} />
            </Spin>
        );
    }

    const s = plan.summary;
    const unowned = plan.unowned_files ?? [];
    const countOfChosen = key => unowned.reduce((sum, file) => sum + (file.selected ? file[key].length : 0), 0);
    const fileErrors = countOfChosen("errors");
    const fileWarnings = countOfChosen("warnings");
    const rowErrors = s.errors - plan.errors.length - fileErrors;
    const rowWarnings = s.warnings - plan.warnings.length - fileWarnings;
    // Shown by FoldersToCreateAlert when the plan creates folders: not repeated below
    const shownApart = (plan.folders_to_create ?? []).length > 0 ? [FOLDER_CREATED, SERIES_FOLDER_CREATED] : [];
    const listedWarnings = plan.warnings.filter(issue => !shownApart.includes(issue.code));

    return (
        <Spin spinning={loading || !fresh} description="Updating the preview...">
            <Space orientation="vertical" style={{ width: "100%", opacity: fresh ? 1 : 0.6 }}>
                {/* On a phone the button goes under the sentence, which needs the row */}
                <div style={{ display: "flex", flexWrap: "wrap", justifyContent: "space-between", alignItems: "flex-start", gap: 8 }}>
                    <Text strong style={{ flex: "1 1 240px" }}>{describeOperation(plan)}</Text>
                    {reloadButton}
                </div>

                <Space wrap size={[4, 4]}>
                    <Tag>{s.downloads} download(s)</Tag>
                    {unowned.length > 0 && <Tag>{s.unowned_files} of {unowned.length} file(s) without a record</Tag>}
                    <Tag color={s.files > 0 ? "processing" : "default"}>{s.files} file(s) moved on disk</Tag>
                    {planCounters(plan).map(c => (
                        <Tag key={c.key} color={c.count > 0 ? c.color : "default"}>{c.label}: {c.count}</Tag>
                    ))}
                    <Tag color={s.errors > 0 ? "error" : "default"}>Errors: {s.errors}</Tag>
                    <Tag color={s.warnings > 0 ? "warning" : "default"}>Warnings: {s.warnings}</Tag>
                </Space>

                {applyError && <Alert type="error" showIcon title="The operation failed" description={applyError} />}

                {!plan.can_apply && (
                    <Alert
                        type="error"
                        showIcon
                        title="Blocking errors: the operation cannot be applied until they are solved"
                        description={
                            <>
                                {plan.errors.map((issue, index) => <div key={index}>{issue.message}</div>)}
                                {fileErrors > 0 && <div>{fileErrors} error(s) on files without a record: see the Issues column below, and untick those files or solve the errors.</div>}
                                {rowErrors > 0 && <div>{rowErrors} error(s) on single downloads: see the rows in red below.</div>}
                            </>
                        }
                    />
                )}

                <FoldersToCreateAlert plan={plan} />

                {(listedWarnings.length > 0 || rowWarnings > 0 || fileWarnings > 0) && (
                    <Alert
                        type="warning"
                        showIcon
                        title="Warnings"
                        description={
                            <>
                                {listedWarnings.map((issue, index) => <div key={index}>{issue.message}</div>)}
                                {fileWarnings > 0 && <div>{fileWarnings} warning(s) on files without a record: see the Issues column below.</div>}
                                {rowWarnings > 0 && <div>{rowWarnings} warning(s) on single downloads: see the Issues column below.</div>}
                            </>
                        }
                    />
                )}

                {unowned.length > 0 && <UnownedFilesTable files={unowned} chosen={unownedFiles} onChange={onUnownedFilesChange} />}

                <ReorganizationRowsTable rows={plan.rows} emptyText={noDownloadsText(plan)} />
            </Space>
        </Spin>
    );
}

/**
 * Large drawer on the right used by the season folder dialogs and the library check actions: the preview is a wide
 * table, so it gets the whole height and 70% of the width (at least 1300px, at most 95% of the screen; the whole width
 * on phones). It can be resized from its edge; the dragged width is kept until the drawer is unmounted. Cancel and the
 * action are in the footer.
 *
 * @param {() => void} onClosed called once the drawer has finished closing (reset the dialog state there)
 * @param {?React.ReactNode} footer replaces Cancel and the action (e.g. a single "Close" once a result is shown);
 *        null (default) for the usual footer
 */
export function ReorganizationDrawer({ open, title, onClose, onClosed, okText, onOk, okDisabled, okDanger = false, loading, footer = null, children }) {
    const { size, resizable } = useDrawerSize("min(95vw, max(1300px, 70vw))");

    return (
        <Drawer
            open={open}
            title={title}
            placement="right"
            size={size}
            resizable={resizable}
            destroyOnHidden
            onClose={onClose}
            afterOpenChange={opened => {
                if (!opened) {
                    onClosed?.();
                }
            }}
            footer={
                <Space style={{ display: "flex", justifyContent: "flex-end" }}>
                    {footer ?? (
                        <>
                            <Button onClick={onClose}>Cancel</Button>
                            <Button type="primary" danger={okDanger} disabled={okDisabled} loading={loading} onClick={onOk}>
                                {okText}
                            </Button>
                        </>
                    )}
                </Space>
            }
        >
            {children}
        </Drawer>
    );
}
