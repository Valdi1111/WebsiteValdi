import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import ExternalTitleLink from "@AnimeBundle/components/ExternalTitleLink";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import { useDetailDrawer } from "@AnimeBundle/components/detail/DetailDrawerContext";
import { DOWNLOAD_OUTCOME_CATALOG, PROVIDER_CATALOG } from "@AnimeBundle/components/downloads/downloadCatalogs";
import { CatalogTag, errorDetail } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { triggerTrackerOf, useSeasonFolderDialog } from "@AnimeBundle/components/season-folders/SeasonFolderShortcut";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import {
    DownloadOutlined,
    ExclamationCircleFilled,
    ExclamationCircleOutlined,
    EyeOutlined,
    FolderAddOutlined,
    GlobalOutlined,
    LoadingOutlined,
    ReloadOutlined,
    StopOutlined,
} from "@ant-design/icons";
import {
    Alert,
    App,
    Button,
    Col,
    Drawer,
    Empty,
    Form,
    Input,
    Row,
    Space,
    Spin,
    Switch,
    Table,
    Tag,
    Tooltip,
    Typography,
} from "antd";
import React from "react";

const { Text, Link } = Typography;

// The server takes at most this many chosen episodes per request (episode_urls)
const MAX_CHOSEN = 500;

const small = { fontSize: 12 };
const noMargin = { marginInlineEnd: 0 };

const INITIAL_VALUES = { url: "", all: false, filter: true, chosen: false };

/**
 * @typedef {Object} DownloadAddPrefill what a view that already knows the episodes opens the drawer with
 * @property {string} url the provider episode page
 * @property {string[]} episodeUrls the episodes of that page to preview (the "episode_url" of the preview rows)
 * @property {string} label what they are, for the switch that limits the preview to them ("Only the missing episodes")
 * @property {?React.ReactNode} [note] shown above the inputs
 */

const PREVIEW_LOADING_TEXT = "Reading the page resolves the download link of every episode it reads: with \"All episodes of the page\" on, this can take a while.";
const SAVE_LOADING_TEXT = "Saving the chosen episodes: their download links are resolved again, this can take a while.";

/**
 * The inputs of a request as the server gets them (the URL trimmed), from the form values. The episodes the drawer was
 * opened with ("prefill") only apply to their own page: with another URL they would all be missing from it.
 *
 * @param {?{url: string, episodeUrls: string[]}} prefill
 * @returns {{url: string, all: boolean, filter: boolean, manual: true, episode_urls: string[]|undefined}}
 */
function requestOf(values, prefill) {
    const url = String(values?.url ?? "").trim();
    const chosen = prefill !== null && values?.chosen === true && url === prefill.url;
    return {
        url,
        // The server ignores it with a choice of episodes
        all: !chosen && values?.all === true,
        filter: values?.filter !== false,
        // Not an automatic download: the list statuses of the Settings page do not matter, and a cancelled or deleted
        // episode is queued again
        manual: true,
        episode_urls: chosen ? prefill.episodeUrls : undefined,
    };
}

/**
 * Whether two requests have the same inputs (a preview is only valid for the inputs it was loaded with). The chosen
 * episodes are always the array of the prefill, or none
 */
function sameRequest(a, b) {
    return !!a && !!b && a.url === b.url && a.all === b.all && a.filter === b.filter && a.episode_urls === b.episode_urls;
}

/**
 * The rows of an answer with their key: the URL of the provider episode page. A result without one (only a retry or a switch has
 * none, never a page request) gets a placeholder key and cannot be chosen.
 *
 * @param {DownloadRequestRow[]} results
 */
function rowsOf(results) {
    return (results ?? []).map((row, index) => ({ ...row, key: row.episode_url ?? `#${index}` }));
}

/**
 * Whether a row can be ticked: the server says so ("selectable") and it has an episode page URL to send back
 */
const canChoose = row => row.selectable === true && !!row.episode_url;

/**
 * The ticked rows of a new preview: the server's "default_selected". When the same inputs are previewed again (after
 * a season folder was associated, or "Preview" pressed twice), a row that was already there with the same outcome
 * keeps the user's choice.
 *
 * @param {Object[]} rows the rows of the new preview
 * @param {?{rows: Object[], ticked: string[]}} previous the preview shown before, with the same inputs
 * @returns {string[]} the keys of the ticked rows
 */
function initialTicks(rows, previous) {
    const before = previous ? new Map(previous.rows.map(row => [row.key, row])) : null;
    return rows
        .filter(canChoose)
        .filter(row => {
            const old = before?.get(row.key);
            if (old && old.outcome === row.outcome && canChoose(old)) {
                return previous.ticked.includes(row.key);
            }
            return row.default_selected === true;
        })
        .map(row => row.key);
}

/**
 * [outcome, count] of some rows, in the order of DOWNLOAD_OUTCOME_CATALOG
 */
function outcomeCounts(rows) {
    const counts = new Map();
    rows.forEach(({ outcome }) => counts.set(outcome, (counts.get(outcome) ?? 0) + 1));
    const order = Object.keys(DOWNLOAD_OUTCOME_CATALOG);
    const rank = outcome => (order.includes(outcome) ? order.indexOf(outcome) : order.length);
    return [...counts.entries()].sort(([a], [b]) => rank(a) - rank(b));
}

/**
 * Folder and file of a download on one line ("folder/file"); the folder alone when it has no file name yet
 */
function pathOf(download) {
    const folder = download?.folder ?? null;
    const file = download?.file ?? null;
    if (file === null) {
        return folder;
    }
    return folder === null ? file : `${folder.replace(/\/+$/, "")}/${file}`;
}

/**
 * Title, server message and what to do about a failed request, by status: a 400 while "Only anime in my lists" is on
 * may be an anime not in the lists; a 409 is a busy library (or an operation waiting for its recovery); a 502 is a
 * provider page that could not be read; a 504 is a gateway that gave up waiting (many episodes to resolve).
 *
 * @param err the axios error
 * @param {{filter: boolean}} request the request that failed
 * @param {boolean} saving whether it was the download (else the preview)
 * @returns {{title: string, detail: string, hint: ?string}}
 */
function describeError(err, request, saving) {
    const detail = errorDetail(err, saving ? "The download request failed." : "The preview could not be loaded.");
    switch (err?.response?.status) {
        case 400:
            return {
                title: "The page cannot be added",
                detail,
                hint: request.filter
                    ? "If its anime is not in your lists, turn off \"Only anime in my lists\" to add it anyway."
                    : null,
            };
        case 409:
            return {
                title: "The anime library is busy",
                detail,
                hint: "A season folder operation is running or waits for its recovery (see the banner of the page): try again once it is done.",
            };
        case 502:
            return {
                title: "The provider page could not be read",
                detail,
                hint: "The provider may be down, or its page may have changed: try again later.",
            };
        case 504:
            return {
                title: "The request took too long",
                detail,
                hint: saving
                    ? "Choose fewer episodes and try again. Some may have been saved anyway: check the Downloads page first."
                    : "Reading every episode of a long series can go past the time limit of the server: turn off \"All episodes of the page\" to read only the episode of the URL, or try again later.",
            };
        default:
            return { title: saving ? "The download failed" : "The preview failed", detail, hint: null };
    }
}

/**
 * One tag per outcome with how many rows have it
 */
function OutcomeCounters({ rows }) {
    return (
        <Space wrap size={[4, 4]}>
            {outcomeCounts(rows).map(([outcome, count]) => {
                const config = DOWNLOAD_OUTCOME_CATALOG[outcome];
                return (
                    <Tag key={outcome} color={config?.color} style={noMargin}>
                        {config?.text ?? outcome}: {count}
                    </Tag>
                );
            })}
        </Space>
    );
}

/**
 * The notes of a row: the server message, the warning of a redownload (it replaces the file on disk) and the
 * downloads of another provider this episode refuses (retired), each opening its details
 */
function RowNotes({ row, onOpenDownload }) {
    const retired = row.retired ?? [];
    return (
        <>
            {row.message && <div><Text>{row.message}</Text></div>}
            {row.outcome === "redownload" && (
                <div><Text type="danger"><ExclamationCircleOutlined /> Replaces the file on disk.</Text></div>
            )}
            {retired.map(item => (
                <div key={item.id}>
                    <Text type="secondary" style={small}>
                        <StopOutlined /> Refuses download{" "}
                        <Link
                            onClick={event => {
                                // In the result the row opens its own download
                                event.stopPropagation();
                                onOpenDownload(item.id);
                            }}
                        >
                            #{item.id}
                        </Link>
                        {" "}of {PROVIDER_CATALOG[item.provider]?.text ?? item.provider}
                        {item.episode ? ` (episode ${item.episode})` : ""}
                    </Text>
                </div>
            ))}
        </>
    );
}

/**
 * The episodes of a request, one row per provider episode: its download (an existing one opens its details; "New" when
 * the preview would create it), the episode number on the page, the episode after the offset (with the original when
 * it differs), the folder and file on one line, the outcome and the notes. The outcome is the result of a row, never
 * the download state, which a preview only simulates.
 *
 * @param {Object[]} rows rows of rowsOf()
 * @param {?{ticked: string[], onChange: (keys: string[]) => void, disabled: boolean}} selection the checkboxes of a
 *        preview; null in the result
 * @param {(id: number) => void} onOpenDownload opens the details of a download
 * @param {boolean} saved the rows are the result of a download: a row with a download opens its details
 */
function EpisodeRowsTable({ rows, selection = null, onOpenDownload, saved = false }) {
    const columns = [
        {
            title: "Download",
            key: "download",
            width: 100,
            render: (_, row) => {
                const id = row.download?.id ?? null;
                if (id === null) {
                    return saved ? <Text type="secondary">-</Text> : (
                        <Tooltip title="No download yet: the preview would create it">
                            <Text type="secondary">New</Text>
                        </Tooltip>
                    );
                }
                return (
                    <Link
                        onClick={event => {
                            // The row of a result opens the same details
                            event.stopPropagation();
                            onOpenDownload(id);
                        }}
                    >
                        #{id}
                    </Link>
                );
            },
        },
        {
            title: <Tooltip title="The episode number on the provider page, before the season folder offset">Provider episode</Tooltip>,
            dataIndex: "provider_episode",
            width: 110,
            render: episode => episode ?? <Text type="secondary">-</Text>,
        },
        {
            // The provider episode is in its own column: only the number after the offset here
            title: <Tooltip title="The episode number after the season folder offset">Episode</Tooltip>,
            key: "episode",
            width: 110,
            render: (_, row) => <Text strong>{row.download?.episode ?? row.download?.original_episode ?? "-"}</Text>,
        },
        {
            title: "Folder and file",
            key: "path",
            // One line: the whole path is in the tooltip
            ellipsis: { showTitle: false },
            render: (_, row) => {
                const path = pathOf(row.download);
                if (path === null) {
                    return <Text type="secondary">-</Text>;
                }
                return (
                    <Tooltip title={path} placement="topLeft">
                        <span>
                            {path}
                            {row.download?.file == null && <Text type="secondary"> (no file name yet)</Text>}
                        </span>
                    </Tooltip>
                );
            },
        },
        {
            title: "Outcome",
            dataIndex: "outcome",
            width: 240,
            render: outcome => <CatalogTag catalog={DOWNLOAD_OUTCOME_CATALOG} value={outcome} style={noMargin} />,
        },
        {
            title: "Message",
            key: "message",
            width: 340,
            render: (_, row) => <RowNotes row={row} onOpenDownload={onOpenDownload} />,
        },
    ];

    return (
        <Table
            size="small"
            rowKey="key"
            columns={columns}
            dataSource={rows}
            scroll={{ x: 1150 }}
            pagination={rows.length > 50 ? { pageSize: 50, size: "small", showSizeChanger: false } : false}
            rowSelection={selection ? {
                selectedRowKeys: selection.ticked,
                onChange: keys => selection.onChange(keys.map(String)),
                // "Select all" acts on every page: the drawer has its own buttons
                hideSelectAll: true,
                getCheckboxProps: row => ({ disabled: selection.disabled || !canChoose(row) }),
            } : undefined}
            onRow={saved ? row => (row.download?.id ? {
                onClick: () => onOpenDownload(row.download.id),
                style: { cursor: "pointer" },
            } : {}) : undefined}
        />
    );
}

/**
 * The anime of the rows whose files go to the temp folder ("no_season_folder" true), one per trigger tracker and id,
 * with how many episodes; rows without a usable trigger tracker are only counted. The server sets the flag (true or
 * false) only on rows whose outcome writes a file (created, waiting_link, retried, redownload): null elsewhere, so
 * refusals and "already..." rows never count.
 *
 * @returns {{groups: {key: string, trigger: {tracker: string, tracker_id: number}, count: number}[], total: number}}
 */
function noSeasonFolderGroups(rows) {
    const groups = new Map();
    let total = 0;
    rows.filter(row => row.no_season_folder === true).forEach(row => {
        total++;
        const trigger = triggerTrackerOf(row.download);
        if (trigger === null) {
            return;
        }
        const key = `${trigger.tracker}:${trigger.tracker_id}`;
        const group = groups.get(key) ?? { key, trigger, count: 0 };
        group.count++;
        groups.set(key, group);
    });
    return { groups: [...groups.values()], total };
}

/**
 * Alert of the episodes whose anime has no season folder (their files go to the temp folder), with "Associate folder"
 * for each anime: it opens the season folder dialog of that anime (looked up first: it may have one by now). Nothing
 * when no row has "no_season_folder" true (null: no trigger tracker, or an outcome that writes no file).
 *
 * @param {Object[]} rows rows of the shown preview
 * @param seasonFolderDialog the useSeasonFolderDialog() of the drawer
 * @param {boolean} disabled while a request runs
 */
function NoSeasonFolderAlert({ rows, seasonFolderDialog, disabled }) {
    const api = useBackendApi();
    const { groups, total } = React.useMemo(() => noSeasonFolderGroups(rows), [rows]);
    if (total === 0) {
        return null;
    }
    return (
        <Alert
            type="warning"
            showIcon
            title={`${total} episode(s) go to the temp folder`}
            description={
                <>
                    <div>
                        Their anime has no season folder, so the files are saved in the temp folder with the provider
                        names. Associate a folder to save them in the right place: the preview then runs again.
                    </div>
                    {groups.map(({ key, trigger, count }) => {
                        const tracker = TRACKER_CATALOG[trigger.tracker];
                        const ref = `add:${key}`;
                        return (
                            <div key={key} style={{ display: "flex", alignItems: "center", gap: 8, flexWrap: "wrap", marginTop: 6 }}>
                                <ExternalTitleLink
                                    id={trigger.tracker_id}
                                    url={tracker.buildAnimeUrl(trigger.tracker_id)}
                                    fetchTitle={() => api.tracker().animeTitle(trigger.tracker, trigger.tracker_id)}
                                />
                                <Text type="secondary">
                                    {tracker.label} {trigger.tracker_id}, {count} episode(s)
                                </Text>
                                <Button
                                    size="small"
                                    icon={<FolderAddOutlined />}
                                    disabled={disabled}
                                    loading={seasonFolderDialog.checking === ref}
                                    onClick={() => seasonFolderDialog.checkAndOpen(trigger.tracker, trigger.tracker_id, ref)}
                                >
                                    Associate folder
                                </Button>
                            </div>
                        );
                    })}
                </>
            }
        />
    );
}

/**
 * What "Download" will do to the chosen rows, for the confirmation: how many per outcome, the files a redownload
 * replaces (in red), the refusals recorded and the files that go to the temp folder ("no_season_folder" true only)
 */
function DownloadConfirmSummary({ rows }) {
    const replaced = rows.filter(row => row.outcome === "redownload").length;
    const refused = rows.filter(row => row.outcome === "rejected_provider" || row.outcome === "rejected_collision").length;
    const temp = rows.filter(row => row.no_season_folder === true).length;
    return (
        <Space orientation="vertical" size={4} style={{ width: "100%" }}>
            <Text>{rows.length} episode(s) are saved, as the preview showed:</Text>
            <ul style={{ margin: 0, paddingInlineStart: 18 }}>
                {outcomeCounts(rows).map(([outcome, count]) => (
                    <li key={outcome}>{DOWNLOAD_OUTCOME_CATALOG[outcome]?.text ?? outcome}: {count}</li>
                ))}
            </ul>
            {replaced > 0 && (
                <Text strong type="danger">{replaced} file(s) on disk are replaced by a new download.</Text>
            )}
            {refused > 0 && (
                <Text>
                    {refused} refusal(s) are recorded: "Switch provider and download" in the details of a download
                    refused for its provider starts it.
                </Text>
            )}
            {temp > 0 && <Text type="warning">{temp} go to the temp folder: their anime has no season folder.</Text>}
            <Text type="secondary">
                The link of each episode is resolved again, so this can take a while. An outcome may differ from the
                preview if the page or the library changed meanwhile.
            </Text>
        </Space>
    );
}

/**
 * "Add download": a drawer on the right (full width on phones) to download the episodes of a provider page (admins).
 *
 * - Inputs: the URL of an episode page, "All episodes of the page" (off: only the episode of the URL) and "Only anime
 *   in my lists" (on: the anime must be in a cached tracker list).
 * - Opened with a `prefill` (the missing episodes of a season folder) it starts from its URL and previews at once, only
 *   the episodes of the prefill (the "episode_urls" of the request). The switch that limits the preview to them is on;
 *   off, or with another URL, the drawer works as without prefill. More episodes than the server takes at once are
 *   cut to the first ones, and it says so.
 * - "Preview" is mandatory: POST /downloads with save false lists what the download would do to each provider episode,
 *   one row per episode (its "episode_url" is the key), with its outcome (never the simulated download state). A
 *   preview of other inputs replaces one still loading (the late answer is dropped; the same inputs again do not
 *   restart it, unless the library changed meanwhile). Changing the URL or a switch afterwards makes the
 *   preview out of date, and so does a library change while it is shown or loading (libraryVersion: a season folder
 *   created, edited or deleted, a recovery), except the one of "Associate folder" below, which previews again by
 *   itself, and a download change (downloadsVersion: a retry or a provider switch, e.g. from a detail opened from a
 *   row): "Download" stays disabled until "Preview" runs again (nothing is previewed while typing).
 * - The rows the server marks "selectable" have a checkbox, ticked at first when "default_selected"; "Select all" and
 *   "Select none" act on those rows only. A redownload warns that it replaces the file on disk; the downloads of
 *   another provider an episode refuses are named in its row.
 * - When the anime of some rows has no season folder, an alert says their files go to the temp folder, with
 *   "Associate folder" per anime (the season folder dialog, rendered next to the drawer so that it opens above it);
 *   once the folder is applied the library counts as changed and the preview runs again by itself.
 * - "Download (N)" asks for a confirmation with what happens per outcome (one confirmation at a time), then POSTs save
 *   true with the same inputs and the chosen rows' episode_urls; at most 500 rows, the server limit (the counter says
 *   so when more are ticked). The drawer then shows the real outcomes; a row with a download opens its
 *   details. Chosen episodes the page no longer has ("missing") are listed, with "Preview again"; a preview of the
 *   episodes of a prefill lists them too.
 * - Errors are shown in the drawer with the server message and what to do; a 409 also asks the recovery banner to
 *   check again.
 * - The drawer cannot be closed while the download is being saved. Closing it after a download was sent calls
 *   `onSaved` once, right away (the page reloads its table; not after the closing animation, which a new opening
 *   would cut short).
 *
 * The page builds a new drawer (a new key) for each opening, so each one starts empty, or from its prefill.
 *
 * @param {boolean} open
 * @param {(open: boolean) => void} setOpen
 * @param {?DownloadAddPrefill} [prefill] read once, when the drawer is built
 * @param {() => void} [onSaved] called once when the drawer is closed, if a download was sent
 */
export default function DownloadAddDrawer({ open, setOpen, prefill: givenPrefill = null, onSaved }) {
    const api = useBackendApi();
    const { modal } = App.useApp();
    const { openDetail, libraryVersion, downloadsVersion, notifyLibraryChanged, requestPendingCheck } = useDetailDrawer();
    // As the season folder drawers: the table is wide. The table builds a new drawer at each opening, so each one
    // starts again at this width
    const { size, resizable } = useDrawerSize("min(95vw, max(1300px, 70vw))");
    const [form] = Form.useForm();

    // Kept as it was at the opening: its array of episodes tells whether two requests are the same (sameRequest)
    const [prefill] = React.useState(() => givenPrefill && {
        ...givenPrefill,
        episodeUrls: givenPrefill.episodeUrls.slice(0, MAX_CHOSEN),
        cut: Math.max(0, givenPrefill.episodeUrls.length - MAX_CHOSEN),
    });
    const [initialValues] = React.useState(() => prefill ? { ...INITIAL_VALUES, url: prefill.url, chosen: true } : INITIAL_VALUES);

    // The current inputs, compared with the ones of the shown preview
    const watchedUrl = Form.useWatch("url", form);
    const watchedAll = Form.useWatch("all", form);
    const watchedFilter = Form.useWatch("filter", form);
    const watchedChosen = Form.useWatch("chosen", form);
    const current = requestOf({
        url: watchedUrl ?? initialValues.url,
        all: watchedAll ?? initialValues.all,
        filter: watchedFilter ?? initialValues.filter,
        chosen: watchedChosen ?? initialValues.chosen,
    }, prefill);

    // {request, rows, missing}: the shown preview and the exact inputs it was loaded with
    const [preview, setPreview] = React.useState(null);
    // Keys of the ticked rows of the preview
    const [ticked, setTicked] = React.useState([]);
    // {request, rows, missing}: what the download did, once saved
    const [result, setResult] = React.useState(null);
    // The request running: "preview", "save" or null
    const [loading, setLoading] = React.useState(null);
    // {request, title, detail, hint}: the last failure, shown while the inputs are the ones that failed
    const [error, setError] = React.useState(null);
    // What changed since the shown (or loading) preview was sent, so that its outcomes may be out of date: "library"
    // (a season folder or a recovery: folders and files may have moved), "downloads" (a retry or a provider switch)
    // or null. A library change wins: it says more
    const [changedSince, setChangedSince] = React.useState(null);

    // A download was sent: the page reloads its table when the drawer is closed
    const sent = React.useRef(false);
    // Only the answer of the latest request is kept: a new preview replaces one still loading
    const sequence = React.useRef(0);
    // The download is being saved: set at once, before the re-render, so that it is never sent twice
    const saving = React.useRef(false);
    // The confirmation of "Download" is open: a second click does not open another one
    const confirming = React.useRef(false);
    // The inputs of the preview being loaded (null when none is): the same inputs again do not restart it
    const loadingRequest = React.useRef(null);
    // The next library change is the one of "Associate folder", whose preview runs again by itself
    const ownLibraryChange = React.useRef(false);
    const seenLibraryVersion = React.useRef(libraryVersion);
    const seenDownloadsVersion = React.useRef(downloadsVersion);
    // Read by runPreview, which must see the latest value (not the one of its render)
    const changedSinceRef = React.useRef(changedSince);
    changedSinceRef.current = changedSince;
    // Read by the preview answer, which must see the latest preview and ticks (not the ones of its render)
    const previewRef = React.useRef(preview);
    previewRef.current = preview;
    const tickedRef = React.useRef(ticked);
    tickedRef.current = ticked;

    const onOpenDownload = React.useCallback(id => openDetail({ type: "download", id }), [openDetail]);

    const failed = React.useCallback((err, request, saving) => {
        setError({ request, ...describeError(err, request, saving) });
        if (err?.response?.status === 409) {
            // Busy library: a season folder operation may wait for its recovery
            requestPendingCheck();
        }
    }, [requestPendingCheck]);

    // The form's onFinish: the inputs are valid
    const runPreview = React.useCallback(values => {
        // Never during a save (the inputs are disabled then)
        if (saving.current) {
            return;
        }
        const request = requestOf(values, prefill);
        // A preview still loading is replaced by one of other inputs; the same inputs again (Enter pressed twice)
        // would only restart it, unless the library changed since it was sent
        if (sameRequest(loadingRequest.current, request) && changedSinceRef.current === null) {
            return;
        }
        loadingRequest.current = request;
        const id = ++sequence.current;
        setLoading("preview");
        setError(null);
        setChangedSince(null);
        api.downloads().add({ ...request, save: false })
            .then(res => {
                if (id !== sequence.current) {
                    return;
                }
                const rows = rowsOf(res.data?.results);
                const shown = previewRef.current;
                const previous = shown && sameRequest(shown.request, request)
                    ? { rows: shown.rows, ticked: tickedRef.current }
                    : null;
                setPreview({ request, rows, missing: res.data?.missing ?? [] });
                setTicked(initialTicks(rows, previous));
            }, err => {
                if (id !== sequence.current) {
                    return;
                }
                // Without a valid preview nothing can be downloaded
                setPreview(null);
                setTicked([]);
                failed(err, request, false);
            })
            .finally(() => {
                if (id === sequence.current) {
                    loadingRequest.current = null;
                    setLoading(null);
                }
            });
    }, [api, failed, prefill]);

    // With a prefill the inputs are complete: the preview runs at once (it saves nothing)
    const previewedAtOpening = React.useRef(false);
    React.useEffect(() => {
        if (prefill && !previewedAtOpening.current) {
            previewedAtOpening.current = true;
            runPreview(initialValues);
        }
    }, [prefill, initialValues, runPreview]);

    // After a season folder was associated: the library changed, and the files of the anime now go to its folder. The
    // preview runs again by itself, so this change does not mark it out of date
    const seasonFolderDialog = useSeasonFolderDialog({
        onApplied: () => {
            ownLibraryChange.current = true;
            notifyLibraryChanged();
            form.submit();
        },
        onFailed: requestPendingCheck,
    });

    // Any other library change (a season folder edited or deleted, a recovery, e.g. from a detail opened from a row)
    // makes the shown or loading preview out of date
    React.useEffect(() => {
        if (seenLibraryVersion.current === libraryVersion) {
            return;
        }
        seenLibraryVersion.current = libraryVersion;
        if (ownLibraryChange.current) {
            ownLibraryChange.current = false;
            return;
        }
        setChangedSince("library");
    }, [libraryVersion]);

    // A download changed (a retry or a provider switch, e.g. from a detail opened from a row): its row may be out of date
    React.useEffect(() => {
        if (seenDownloadsVersion.current === downloadsVersion) {
            return;
        }
        seenDownloadsVersion.current = downloadsVersion;
        setChangedSince(changed => changed ?? "downloads");
    }, [downloadsVersion]);

    const inputsChanged = preview !== null && !sameRequest(preview.request, current);
    const fresh = preview !== null && !inputsChanged && changedSince === null;
    const choosable = preview ? preview.rows.filter(canChoose) : [];
    const chosen = choosable.filter(row => ticked.includes(row.key));
    const canDownload = fresh && loading === null && chosen.length > 0 && chosen.length <= MAX_CHOSEN;

    let downloadBlocked = null;
    if (preview !== null && loading === null) {
        if (inputsChanged) {
            downloadBlocked = "The inputs changed: run \"Preview\" again.";
        } else if (changedSince === "library") {
            downloadBlocked = "The library changed: run \"Preview\" again.";
        } else if (changedSince === "downloads") {
            downloadBlocked = "A download changed: run \"Preview\" again.";
        } else if (chosen.length === 0) {
            downloadBlocked = "Choose at least one episode.";
        } else if (chosen.length > MAX_CHOSEN) {
            downloadBlocked = `At most ${MAX_CHOSEN} episodes per download: untick some.`;
        }
    }

    const download = () => {
        if (!canDownload || saving.current || confirming.current) {
            return;
        }
        confirming.current = true;
        // Snapshot of what is shown now: the confirmation and the request refer to exactly these rows
        const { request } = preview;
        const rows = chosen;
        modal.confirm({
            icon: <ExclamationCircleFilled />,
            title: `Download ${rows.length} episode(s)?`,
            width: 560,
            content: <DownloadConfirmSummary rows={rows} />,
            okText: `Download (${rows.length})`,
            // Ok or Cancel: another confirmation can open once this one is gone
            afterClose: () => {
                confirming.current = false;
            },
            onOk: () => {
                if (saving.current) {
                    return;
                }
                // The confirmation closes at once: the drawer shows the progress, which can take a while. No preview
                // can be loading (Download needs a finished one); the new sequence would drop its answer anyway
                saving.current = true;
                loadingRequest.current = null;
                ++sequence.current;
                sent.current = true;
                setLoading("save");
                setError(null);
                api.downloads().add({ ...request, save: true, episode_urls: rows.map(row => row.episode_url) })
                    // Two handlers, not then/catch: an exception after a success must not be reported as a failure
                    .then(res => {
                        setResult({ request, rows: rowsOf(res.data?.results), missing: res.data?.missing ?? [] });
                    }, err => failed(err, request, true))
                    .finally(() => {
                        saving.current = false;
                        setLoading(null);
                    });
            },
        });
    };

    // "Preview again" from the result (chosen episodes missing from the page): back to the inputs, previewed again
    const previewAgain = () => {
        setResult(null);
        setPreview(null);
        setTicked([]);
        // A fresh start: no ticks carried over from the preview before the download
        previewRef.current = null;
        form.submit();
    };

    const close = () => {
        // The download being saved must reach its result: the page reloads its table after it
        if (loading === "save") {
            return;
        }
        setOpen(false);
        // Right away, not after the closing animation: "Add Download" pressed again meanwhile replaces this drawer
        if (sent.current) {
            sent.current = false;
            onSaved?.();
        }
    };

    const shownError = error && sameRequest(error.request, result?.request ?? current) ? error : null;
    const busy = loading !== null;

    const footer = result !== null ? (
        <Button type="primary" onClick={close}>Close</Button>
    ) : (
        <>
            <Button onClick={close} disabled={loading === "save"}>Cancel</Button>
            <Button
                type={fresh ? "default" : "primary"}
                // Not "loading", which ignores clicks: a preview of other inputs replaces the one loading
                icon={loading === "preview" ? <LoadingOutlined /> : <EyeOutlined />}
                disabled={loading === "save"}
                onClick={() => form.submit()}
            >
                Preview
            </Button>
            <Tooltip title={downloadBlocked}>
                {/* A disabled button gets no mouse events: the tooltip is on a wrapper */}
                <span style={{ display: "inline-block" }}>
                    <Button
                        type="primary"
                        icon={<DownloadOutlined />}
                        disabled={!canDownload}
                        loading={loading === "save"}
                        onClick={download}
                    >
                        Download ({chosen.length})
                    </Button>
                </span>
            </Tooltip>
        </>
    );

    const errorAlert = shownError && (
        <Alert
            type="error"
            showIcon
            title={shownError.title}
            description={
                <>
                    <div>{shownError.detail}</div>
                    {shownError.hint && <div>{shownError.hint}</div>}
                </>
            }
        />
    );

    let body;
    if (result !== null) {
        body = (
            <Space orientation="vertical" size={12} style={{ width: "100%" }}>
                <Alert
                    type={result.rows.length > 0 ? "success" : "warning"}
                    showIcon
                    title={result.rows.length > 0 ? `${result.rows.length} episode(s) handled` : "Nothing was saved"}
                    description={result.rows.length > 0
                        ? "The downloads run in the background (the Downloads page shows them). Click a row to open its download."
                        : "None of the chosen episodes is on the page any more."}
                />
                {result.missing.length > 0 && (
                    <Alert
                        type="warning"
                        showIcon
                        title={`${result.missing.length} chosen episode(s) are not on the page any more`}
                        description={
                            <>
                                <div>The page changed since the preview: run the preview again to see its episodes now.</div>
                                <ul style={{ margin: "4px 0 0", paddingInlineStart: 18, maxHeight: 200, overflowY: "auto" }}>
                                    {result.missing.map(url => <li key={url} style={{ wordBreak: "break-all" }}>{url}</li>)}
                                </ul>
                            </>
                        }
                        action={
                            <Button size="small" icon={<ReloadOutlined />} onClick={previewAgain}>
                                Preview again
                            </Button>
                        }
                    />
                )}
                {result.rows.length > 0 && (
                    <>
                        <OutcomeCounters rows={result.rows} />
                        <EpisodeRowsTable rows={result.rows} onOpenDownload={onOpenDownload} saved />
                    </>
                )}
            </Space>
        );
    } else if (preview === null) {
        body = loading === "preview" ? (
            <Spin spinning description={PREVIEW_LOADING_TEXT}>
                <div style={{ minHeight: 160 }} />
            </Spin>
        ) : errorAlert || (
            <Alert
                type="info"
                showIcon
                title={'Run "Preview" first'}
                description={'The preview reads the page and shows what the download would do to each episode, without saving anything. Then choose the episodes and press "Download".'}
            />
        );
    } else {
        const notChoosable = preview.rows.length - choosable.length;
        body = (
            <Spin spinning={busy} description={loading === "save" ? SAVE_LOADING_TEXT : PREVIEW_LOADING_TEXT}>
                <Space orientation="vertical" size={12} style={{ width: "100%" }}>
                    {errorAlert}
                    {!fresh && loading === null && (
                        <Alert
                            type="info"
                            showIcon
                            title={inputsChanged
                                ? "The inputs changed since this preview"
                                : changedSince === "library"
                                    ? "The library changed since this preview"
                                    : "A download changed since this preview"}
                            description={inputsChanged
                                ? 'Run "Preview" again to download: the rows below are the ones of the previous inputs.'
                                : changedSince === "library"
                                    ? 'A season folder was created, edited or deleted, or a recovery ran, so an outcome or a folder may be different now: run "Preview" again to download.'
                                    : 'A download was retried or switched to another provider, so its outcome may be different now: run "Preview" again to download.'}
                        />
                    )}
                    {preview.missing.length > 0 && (
                        <Alert
                            type="warning"
                            showIcon
                            title={`${preview.missing.length} episode(s) are not on the page any more`}
                            description="The page changed since its episodes were read: close this drawer and look for them again."
                        />
                    )}
                    {preview.rows.length === 0 ? (
                        <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="The page has no episode to download." />
                    ) : (
                        <div style={{ opacity: fresh ? 1 : 0.6 }}>
                            <Space orientation="vertical" size={8} style={{ width: "100%" }}>
                                <NoSeasonFolderAlert rows={preview.rows} seasonFolderDialog={seasonFolderDialog} disabled={busy} />
                                <OutcomeCounters rows={preview.rows} />
                                <div style={{ display: "flex", alignItems: "center", gap: 8, flexWrap: "wrap" }}>
                                    <Button
                                        size="small"
                                        disabled={busy || choosable.length === 0}
                                        onClick={() => setTicked(choosable.map(row => row.key))}
                                    >
                                        Select all
                                    </Button>
                                    <Button size="small" disabled={busy || ticked.length === 0} onClick={() => setTicked([])}>
                                        Select none
                                    </Button>
                                    <Text type="secondary">
                                        {chosen.length} of {choosable.length} episode(s) chosen
                                        {notChoosable > 0 && `; ${notChoosable} with nothing to do cannot be chosen`}.
                                    </Text>
                                    {chosen.length > MAX_CHOSEN && (
                                        <Text type="danger">At most {MAX_CHOSEN} per download: untick some.</Text>
                                    )}
                                </div>
                                <EpisodeRowsTable
                                    rows={preview.rows}
                                    selection={{ ticked, onChange: setTicked, disabled: busy }}
                                    onOpenDownload={onOpenDownload}
                                />
                            </Space>
                        </div>
                    )}
                </Space>
            </Spin>
        );
    }

    return (
        <>
            <Drawer
                open={open}
                title="Add download"
                placement="right"
                size={size}
                resizable={resizable}
                destroyOnHidden
                onClose={close}
                footer={
                    <Space wrap style={{ display: "flex", justifyContent: "flex-end" }}>
                        {footer}
                    </Space>
                }
            >
                <Space orientation="vertical" size={16} style={{ width: "100%" }}>
                    {prefill?.note}
                    {prefill?.cut > 0 && (
                        <Alert
                            type="info"
                            showIcon
                            title={`Only the first ${MAX_CHOSEN} episodes`}
                            description={`A download takes at most ${MAX_CHOSEN} episodes: look for the other ${prefill.cut} again after this one.`}
                        />
                    )}
                    <Form
                        form={form}
                        layout="vertical"
                        name="add_download"
                        initialValues={initialValues}
                        disabled={result !== null || loading === "save"}
                        onFinish={runPreview}
                    >
                        <Form.Item
                            label="Episode page URL"
                            name="url"
                            rules={[{ required: true, whitespace: true, message: "Enter the URL of an episode page." }]}
                            extra={`An episode page of ${Object.values(PROVIDER_CATALOG).map(provider => provider.text).join(" or ")}.`}
                        >
                            <Input prefix={<GlobalOutlined />} placeholder="https://..." allowClear autoFocus={!prefill} />
                        </Form.Item>
                        {prefill && (
                            <Form.Item
                                label={`${prefill.label} (${prefill.episodeUrls.length})`}
                                name="chosen"
                                valuePropName="checked"
                                extra="On: the preview reads only these episodes of the page. Off, or with another URL: the choice below applies."
                            >
                                <Switch />
                            </Form.Item>
                        )}
                        <Row gutter={[16, 12]}>
                            <Col xs={24} md={12}>
                                <Form.Item
                                    label="All episodes of the page"
                                    name="all"
                                    valuePropName="checked"
                                    extra="On: every episode listed on the page (on AnimeUnity, only the ones in the language of the URL). Off: only the episode of the URL."
                                    style={{ marginBottom: 0 }}
                                >
                                    {/* Left out, not false: a "disabled" of its own would replace the one of the form */}
                                    <Switch {...(current.episode_urls ? { disabled: true } : {})} />
                                </Form.Item>
                            </Col>
                            <Col xs={24} md={12}>
                                <Form.Item
                                    label="Only anime in my lists"
                                    name="filter"
                                    valuePropName="checked"
                                    extra="On: the page is refused when its anime is in none of your cached tracker lists."
                                    style={{ marginBottom: 0 }}
                                >
                                    <Switch />
                                </Form.Item>
                            </Col>
                        </Row>
                    </Form>
                    {body}
                </Space>
            </Drawer>
            {/* Next to the drawer, not inside it: opened later, it stacks above it with its confirmation */}
            {seasonFolderDialog.dialog}
        </>
    );
}
