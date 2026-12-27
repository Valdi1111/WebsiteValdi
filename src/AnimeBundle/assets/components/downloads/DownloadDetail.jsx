import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import ExternalTitleLink, { useAnimeTitleRequests } from "@AnimeBundle/components/ExternalTitleLink";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import useIsAnimeAdmin from "@AnimeBundle/components/useIsAnimeAdmin";
import { useDetailDrawer, useDetailHost } from "@AnimeBundle/components/detail/DetailDrawerContext";
import {
    DOWNLOAD_FILE_STATUS_CATALOG,
    DOWNLOAD_REMOVED_TAG,
    DOWNLOAD_STATE_CATALOG,
    PROVIDER_CATALOG,
    REJECTED_STATES,
    describeDownloadResult,
} from "@AnimeBundle/components/downloads/downloadCatalogs";
import { useDownloadsLive } from "@AnimeBundle/components/downloads/live/DownloadsLiveContext";
import useDownloadActions, { isCancellable } from "@AnimeBundle/components/downloads/useDownloadActions";
import { DownloadProgressPanel } from "@AnimeBundle/components/downloads/live/DownloadProgressView";
import { CatalogTag, errorDetail } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import {
    SeasonFolderButton,
    SeasonFolderLink,
    triggerTrackerOf,
    useSeasonFolderLookup,
} from "@AnimeBundle/components/season-folders/SeasonFolderShortcut";
import {
    CopyableValue,
    DetailDescriptions,
    DetailLayout,
    DetailSection,
} from "@CoreBundle/components/detail/DetailDrawer";
import { formatDateTimeFromIso } from "@CoreBundle/format-utils";
import { CloseOutlined, DeleteOutlined, DownloadOutlined, ExclamationCircleFilled, PauseCircleOutlined, SwapOutlined } from "@ant-design/icons";
import { Alert, App, Button, Collapse, Table, Tag, Tooltip, Typography } from "antd";
import { FILMS_LIBRARY } from "@AnimeBundle/components/libraryPaths";
import React from "react";

const { Text } = Typography;

// Seconds: the server messages are full sentences
const ACTION_MESSAGE_DURATION = 5;

const noMargin = { marginInlineEnd: 0 };

/**
 * Error of the last finished attempt: a scheduled automatic retry has none yet (same rule as the table "last_error")
 */
function lastAttemptError(attempts) {
    for (const attempt of [...attempts].reverse()) {
        if (attempt.error_message) {
            return attempt.error_message;
        }
        if (attempt.state !== "created") {
            return null;
        }
    }
    return null;
}

/**
 * The title of an anime from the answer of GET /{tracker}/anime-title/{id} (a string or {title}), as
 * ExternalTitleLink reads it; null when there is none
 */
function titleOf(res) {
    const payload = res?.data ?? res;
    if (typeof payload === "string") {
        return payload;
    }
    return typeof payload?.title === "string" ? payload.title : null;
}

/**
 * The tags of the header: the state ("Interrupted" for a download left "downloading" without a worker running it),
 * whether the file of a completed download is on disk, and the "removed" mark. Each one has its meaning in its
 * tooltip.
 */
function DownloadTags({ data }) {
    const { download } = data;
    const fileStatus = data.file_status ? DOWNLOAD_FILE_STATUS_CATALOG[data.file_status] : null;
    return (
        <>
            {data.interrupted
                ? (
                    <Tooltip title="The download stopped without a worker running it: Retry resumes it">
                        <Tag color="warning" icon={<PauseCircleOutlined />} style={noMargin}>Interrupted</Tag>
                    </Tooltip>
                )
                : <CatalogTag catalog={DOWNLOAD_STATE_CATALOG} value={download.state} style={noMargin} />}
            {data.file_status && (
                <Tooltip title={fileStatus?.description}>
                    <Tag color={fileStatus?.color} icon={fileStatus?.icon} style={noMargin}>
                        {fileStatus?.text ?? data.file_status}
                    </Tag>
                </Tooltip>
            )}
            {download.removed_at && (
                <Tooltip title={DOWNLOAD_REMOVED_TAG.description}>
                    <Tag color={DOWNLOAD_REMOVED_TAG.color} icon={DOWNLOAD_REMOVED_TAG.icon} style={noMargin}>
                        {DOWNLOAD_REMOVED_TAG.text}
                    </Tag>
                </Tooltip>
            )}
        </>
    );
}

/**
 * Every attempt of the download, oldest first: its state, the automatic retry it belongs to (0 = the first attempt
 * or a manual one) and when it was due, when it started and finished, the worker that ran it and its error
 */
function AttemptsTable({ attempts }) {
    const columns = [
        {
            title: "#",
            key: "number",
            width: 50,
            // Position in the whole list: the index given to render restarts on every page
            render: (_, attempt) => attempts.indexOf(attempt) + 1,
        },
        {
            title: "State",
            dataIndex: "state",
            width: 170,
            render: state => <CatalogTag catalog={DOWNLOAD_STATE_CATALOG} value={state} style={noMargin} />,
        },
        {
            title: <Tooltip title="Automatic retry number: 0 for the first attempt and the manual ones">Retry</Tooltip>,
            dataIndex: "retry_index",
            width: 70,
            align: "center",
        },
        {
            title: <Tooltip title="When an automatic retry was due">Scheduled</Tooltip>,
            dataIndex: "scheduled_at",
            width: 160,
            render: value => formatDateTimeFromIso(value, "-"),
        },
        {
            title: "Started",
            dataIndex: "started",
            width: 160,
            render: value => formatDateTimeFromIso(value, "-"),
        },
        {
            title: "Finished",
            dataIndex: "completed",
            width: 160,
            render: value => formatDateTimeFromIso(value, "-"),
        },
        {
            title: "Worker",
            dataIndex: "worker",
            width: 180,
            ellipsis: true,
            render: worker => worker ?? "-",
        },
        {
            title: "Error",
            dataIndex: "error_message",
            width: 220,
            ellipsis: { showTitle: false },
            render: error => error
                ? <Tooltip title={error} placement="topLeft">{error}</Tooltip>
                : "-",
        },
    ];
    return (
        <Table
            size="small"
            rowKey="id"
            columns={columns}
            dataSource={attempts}
            scroll={{ x: 1170 }}
            pagination={{ pageSize: 10, size: "small", hideOnSinglePage: true, showSizeChanger: false }}
        />
    );
}

/**
 * The detail of a download, in the detail drawer. The title is the anime of its trigger tracker (the title of the
 * cached list, else the one read from the tracker page, else the tracker link) and "Episode N"; the tags are its state ("Interrupted" when no worker runs a
 * "downloading" one), whether the file of a completed download is on disk, and its "removed" mark.
 *
 * The body shows everything about it: provider, episode (and the episode and file on the provider page, when the
 * season folder offset changed them), dates, the next automatic retry, the worker, the last error, its folder, file
 * and URLs (copyable), the season folder of its trigger anime (clickable: it opens that season folder's detail, for
 * the trigger tracker), its trackers, and a collapsible table of every attempt.
 *
 * Admin actions: Retry (Redownload for a completed one; refused while it runs or when rejected), "Cancel download" for a
 * queued, waiting or running one, Delete for one that does not run (useDownloadActions), "Switch provider and download" for a download rejected because the series follows another provider, and "Associate folder" / "Edit
 * association" for the season folder of the trigger anime (the dialog opens above the drawer). After a retry or a
 * switch the detail reloads; a 409 (refused, e.g. a season folder operation waiting for its recovery) also asks the
 * recovery banners to check again. A retry or a switch does not count as a library change (the downloads table keeps
 * its page and filters); a successful one counts as a download change (notifyDownloadsChanged), which makes the "Add
 * download" preview out of date.
 *
 * Live (DownloadsLiveProvider): the detail reloads by itself, without a spinner, when a "changed" update names this
 * download (lastChangedIds) and each time the live updates (re)connect (lastChangedIds null: anything may have
 * changed); the changes that happened before it opened do not reload it. While the download is "downloading" and not
 * interrupted, a "Progress" section on top shows its live yt-dlp progress (DownloadProgressPanel: bar, size, total,
 * speed, time left, fragments).
 *
 * @param {number} id the download
 */
export default function DownloadDetail({ id }) {
    const api = useBackendApi();
    const { message, modal } = App.useApp();
    const { libraryVersion, notifyDownloadsChanged, requestPendingCheck } = useDetailDrawer();
    const { changesVersion, lastChangedIds } = useDownloadsLive();
    const { seasonFolderDialog } = useDetailHost();
    const isAdmin = useIsAnimeAdmin();

    const [data, setData] = React.useState(null);
    const [error, setError] = React.useState(null);
    // Bumped after a retry or a provider switch: the state shown may be stale
    const [reloadToken, setReloadToken] = React.useState(0);
    // The next load is a background one (a live change): a failure then keeps what is shown, without the warning
    const backgroundReload = React.useRef(false);
    const [animeTitle, setAnimeTitle] = React.useState(null);
    const requestAnimeTitle = useAnimeTitleRequests();

    // Loaded when the detail opens, after every library change (its folder, file and episode may have moved) and
    // after an action; a late answer is dropped
    React.useEffect(() => {
        let active = true;
        const background = backgroundReload.current;
        backgroundReload.current = false;
        api.downloads()
            .getId(id)
            .then(res => {
                if (active) {
                    setData(res.data);
                    setError(null);
                }
            }, err => {
                // A background reload that fails (typically right after a network drop) changes nothing: the next
                // live change or reconnection tries again
                if (active && !background) {
                    setError(errorDetail(err, "The download could not be loaded."));
                }
            });
        return () => {
            active = false;
        };
    }, [api, id, libraryVersion, reloadToken]);

    // A live change of this download (or a (re)connection, lastChangedIds null) reloads it; the version seen when the
    // detail opened is only remembered: the load above already reads the current state
    const seenChangesVersion = React.useRef(changesVersion);
    React.useEffect(() => {
        if (seenChangesVersion.current === changesVersion) {
            return;
        }
        // Two bumps rendered at once: the ids of the first are gone, so reload anyway
        const skipped = changesVersion - seenChangesVersion.current > 1;
        seenChangesVersion.current = changesVersion;
        if (skipped || lastChangedIds === null || lastChangedIds.has(Number(id))) {
            backgroundReload.current = true;
            setReloadToken(token => token + 1);
        }
    }, [changesVersion, lastChangedIds, id]);

    // One object per loaded download (stable for the memo below); the lookups use its primitives, so a reload of the
    // details (after a retry) does not look anything up again
    const trigger = React.useMemo(() => triggerTrackerOf(data?.download), [data]);
    const triggerTracker = trigger?.tracker ?? null;
    const triggerId = trigger?.tracker_id ?? null;
    const seasonLookup = useSeasonFolderLookup(triggerTracker, triggerId, libraryVersion);

    // The title of the trigger anime for the header and the tracker row: the cached list first (no request to the
    // tracker), the tracker page only when the anime is not in the list (404) or the list cannot be read
    React.useEffect(() => {
        if (!triggerTracker || !triggerId) {
            return undefined;
        }
        let active = true;
        api.listAnime()
            .getId(triggerTracker, triggerId)
            .then(res => res.data?.title || Promise.reject(new Error("No title in the list")))
            .catch(() => api.tracker().animeTitle(triggerTracker, triggerId).then(titleOf))
            .then(title => {
                if (active) {
                    setAnimeTitle(title);
                }
            }, err => console.warn(`Could not fetch the title of ${triggerTracker} anime ${triggerId}`, err));
        return () => {
            active = false;
        };
    }, [api, triggerTracker, triggerId]);

    // Runs a retry or a provider switch: withLoadingMessage shows progress and any error (a 409 explains why it was
    // refused), then the outcome replaces its generic success message (same key). A success (refusals are 400/409
    // answers) counts as a download change. The details are reloaded after a refusal too, because the state shown may
    // be stale; a 409 may come from an operation waiting for its recovery.
    const runAction = React.useCallback((key, loadingContent, call) => call(api
        .withLoadingMessage({ key, loadingContent, successContent: 'Done', duration: ACTION_MESSAGE_DURATION })
        .downloads())
        .then(res => {
            // Done (a refusal is an error answer): a preview of "Add download" no longer shows this download as it is
            notifyDownloadsChanged();
            const { type, content } = describeDownloadResult(res.data);
            message.open({ key, type, content, duration: ACTION_MESSAGE_DURATION });
        }, err => {
            if (err?.response?.status === 409) {
                requestPendingCheck();
            }
        })
        .finally(() => setReloadToken(token => token + 1)), [api, message, notifyDownloadsChanged, requestPendingCheck]);

    const onRetryOpen = React.useCallback(() => {
        if (!data) {
            return;
        }
        const isCompleted = data.download.state === "completed";
        // A download still waiting for its link has no file name yet
        const target = data.download.file ?? data.download.episode_url;
        modal.confirm({
            icon: <ExclamationCircleFilled />,
            title: isCompleted
                ? 'Are you sure you want to download this episode again?'
                : 'Are you sure you want to retry this download?',
            content: isCompleted
                ? `${target}: the file is downloaded again and replaced.`
                : target,
            onOk: () => runAction('download-retry-loader', 'Retrying download...', downloads => downloads.retry(data.download.id)),
        });
    }, [data, modal, runAction]);

    const { confirmCancel, confirmDelete } = useDownloadActions(React.useCallback(() => setReloadToken(token => token + 1), []));

    const onSwitchProviderOpen = React.useCallback(() => {
        if (!data) {
            return;
        }
        modal.confirm({
            icon: <ExclamationCircleFilled />,
            title: 'Switch provider and download?',
            content: `Episode ${data.download.original_episode ?? data.download.episode} is downloaded from ${data.download.provider}. The next episodes still come from the main provider of the Settings page.`,
            onOk: () => runAction('download-switch-provider-loader', 'Switching provider...', downloads => downloads.switchProvider(data.download.id)),
        });
    }, [data, modal, runAction]);

    const state = data?.download.state;
    // Running, or unknown (running null: library busy); an interrupted download has no worker and no progress
    const showProgress = state === "downloading" && !data?.interrupted;
    const isRejected = REJECTED_STATES.includes(state);
    // Running (true) cannot be retried; null means unknown (library busy): the server decides
    const canRetry = Boolean(data) && data.running !== true && !isRejected;
    const retryTooltip = data?.running === true
        ? 'The episode is being downloaded right now'
        : isRejected
            ? 'Rejected downloads cannot be retried'
            : state === "completed" ? 'Download the episode again (the file is replaced)' : 'Retry download';

    const lastQueued = data?.attempts?.at(-1);
    const canCancel = isCancellable(state, lastQueued?.state === "created" && Boolean(lastQueued.scheduled_at));

    const sections = React.useMemo(() => {
        if (!data) {
            return null;
        }
        const { download } = data;
        const attempts = data.attempts || [];
        const lastAttempt = attempts.at(-1);
        // An automatic retry is pending when the last attempt is still queued with a due time
        const pendingRetry = lastAttempt?.state === "created" && lastAttempt.scheduled_at ? lastAttempt : null;
        const lastError = lastAttemptError(attempts);
        const worker = attempts.findLast(a => a.worker)?.worker;
        // The episode and file on the provider page, shown only when the season folder offset changed them
        const providerEpisode = download.original_episode !== null && download.original_episode !== undefined
            && download.original_episode !== download.episode ? download.original_episode : null;
        const providerFile = download.original_file && download.original_file !== download.file ? download.original_file : null;

        const summaryItems = [
            {
                key: 'provider',
                label: 'Provider',
                children: <CatalogTag catalog={PROVIDER_CATALOG} value={download.provider} style={noMargin} />,
            },
            {
                key: 'episode',
                label: 'Episode',
                children: download.episode ?? '-',
            },
            providerEpisode !== null && {
                key: 'original_episode',
                label: <Tooltip title="The episode number on the provider page, before the season folder offset">Provider episode</Tooltip>,
                children: providerEpisode,
            },
            {
                key: 'created',
                label: 'Created',
                children: formatDateTimeFromIso(download.created),
            },
            {
                key: 'started',
                label: 'Started',
                children: formatDateTimeFromIso(download.started, "Not started"),
            },
            {
                key: 'completed',
                label: 'Completed',
                children: formatDateTimeFromIso(download.completed, "Not completed"),
            },
            download.removed_at && {
                key: 'removed_at',
                label: <Tooltip title={DOWNLOAD_REMOVED_TAG.description}>Removed</Tooltip>,
                children: formatDateTimeFromIso(download.removed_at),
            },
            pendingRetry && {
                key: 'next_retry',
                label: <Tooltip title={`Automatic retry #${pendingRetry.retry_index}`}>Next retry</Tooltip>,
                children: formatDateTimeFromIso(pendingRetry.scheduled_at),
            },
            worker && {
                key: 'worker',
                label: 'Worker',
                children: worker,
            },
        ].filter(Boolean);

        // Dynamically iterates trackers map (es. myanimelist, anilist, etc.)
        const trackerItems = Object.values(download.trackers || {}).map((t) => {
            const config = TRACKER_CATALOG[t.tracker];
            const isTrigger = trigger !== null && Boolean(t.is_trigger);
            return {
                key: `tracker_${t.tracker}_${t.tracker_id}`,
                label: isTrigger
                    ? <Tooltip title="The trigger tracker: the season folder of this anime decides the folder and the episode">{config?.label ?? t.tracker}</Tooltip>
                    : (config?.label ?? t.tracker),
                wide: true,
                children: (
                    <ExternalTitleLink
                        id={t.tracker_id}
                        url={config ? config.buildAnimeUrl(t.tracker_id) : `#`}
                        initialTitle={isTrigger ? animeTitle : null}
                        // The trigger title is fetched once by the detail
                        fetchTitle={t.tracker_id && !isTrigger ? () => requestAnimeTitle(t.tracker, t.tracker_id) : null}
                    />
                ),
            };
        });

        const pathItems = [
            {
                key: 'folder',
                // The same path in the series library is another folder
                label: download.library === FILMS_LIBRARY ? 'Folder (films library)' : 'Folder',
                children: <CopyableValue value={download.folder} />,
            },
            {
                key: 'file',
                label: 'File',
                children: <CopyableValue value={download.file} placeholder="No file name yet" />,
            },
            providerFile && {
                key: 'original_file',
                label: <Tooltip title="The file name given by the provider, before the season folder offset">Provider file</Tooltip>,
                children: <CopyableValue value={providerFile} />,
            },
            trigger && {
                key: 'season_folder',
                label: <Tooltip title="The season folder of the trigger anime: click it to open its details">Season folder</Tooltip>,
                children: <SeasonFolderLink tracker={trigger.tracker} animeId={trigger.tracker_id} lookup={seasonLookup} />,
            },
            {
                key: 'episode_url',
                label: 'Episode URL',
                children: <CopyableValue value={download.episode_url} />,
            },
            {
                key: 'download_url',
                label: 'Download URL',
                children: <CopyableValue value={download.download_url} />,
            },
            lastError && {
                key: 'last_error',
                label: 'Last error',
                children: <Text type="danger" style={{ wordBreak: "break-word" }}>{lastError}</Text>,
            },
        ].filter(Boolean).map(item => ({ ...item, wide: true }));

        return (
            <>
                <DetailDescriptions items={[...summaryItems, ...trackerItems, ...pathItems]} />
                <DetailSection title="Attempts">
                    <Collapse
                        size="small"
                        items={[{
                            key: 'attempts',
                            label: `Attempts (${attempts.length})`,
                            children: attempts.length > 0
                                ? <AttemptsTable attempts={attempts} />
                                : <Text type="secondary">No attempt yet.</Text>,
                        }]}
                    />
                </DetailSection>
            </>
        );
    }, [data, trigger, seasonLookup, animeTitle, requestAnimeTitle]);

    const episode = data ? (data.download.episode ?? data.download.original_episode ?? "?") : null;
    // What the confirmations call it
    const name = `${animeTitle ?? `Download #${id}`} · Episode ${episode}`;
    const title = data
        ? (
            <>
                {trigger
                    ? (
                        <ExternalTitleLink
                            id={trigger.tracker_id}
                            url={TRACKER_CATALOG[trigger.tracker].buildAnimeUrl(trigger.tracker_id)}
                            initialTitle={animeTitle}
                        />
                    )
                    : `Download #${data.download.id}`}
                <Text type="secondary"> · Episode {episode}</Text>
            </>
        )
        : `Download #${id}`;

    const actions = isAdmin && data ? (
        <>
            <Tooltip title={retryTooltip}>
                <Button
                    size="small"
                    type={state === "rejected_provider" ? "default" : "primary"}
                    icon={<DownloadOutlined />}
                    disabled={!canRetry}
                    onClick={onRetryOpen}
                >
                    {state === "completed" ? "Redownload" : "Retry"}
                </Button>
            </Tooltip>
            {state === "rejected_provider" && (
                <Button size="small" type="primary" icon={<SwapOutlined />} onClick={onSwitchProviderOpen}>
                    Switch provider and download
                </Button>
            )}
            {canCancel && (
                <Button size="small" danger icon={<CloseOutlined />} onClick={() => confirmCancel(id, name)}>
                    Cancel download
                </Button>
            )}
            <Tooltip title={data.running === true ? "The episode is being downloaded right now: cancel the download first" : null}>
                <Button
                    size="small"
                    danger
                    icon={<DeleteOutlined />}
                    disabled={data.running === true}
                    onClick={() => confirmDelete({ ...data.download, file_status: data.file_status }, name)}
                >
                    Delete
                </Button>
            </Tooltip>
            {trigger && (
                <SeasonFolderButton
                    trigger={trigger}
                    lookup={seasonLookup}
                    checking={seasonFolderDialog.checking !== null}
                    onOpen={season => seasonFolderDialog.openDialog(trigger.tracker, trigger.tracker_id, season)}
                    onCheckAndOpen={() => seasonFolderDialog.checkAndOpen(trigger.tracker, trigger.tracker_id)}
                />
            )}
        </>
    ) : null;

    return (
        <DetailLayout
            title={title}
            tags={data ? <DownloadTags data={data} /> : null}
            actions={actions}
            loading={!data && !error}
            error={data ? null : error}
        >
            {/* A failed reload keeps the last details, with the reason */}
            {error && (
                <Alert type="warning" showIcon style={{ marginBottom: 16 }} title="The details could not be reloaded" description={error} />
            )}
            {showProgress && <DownloadProgressPanel id={data.download.id} />}
            {sections}
        </DetailLayout>
    );
}
