import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import ExternalTitleLink from "@AnimeBundle/components/ExternalTitleLink";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import { formatOffset } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import {
    triggerTrackerOf,
    useSeasonFolderDialog,
    useSeasonFolderLookup,
} from "@AnimeBundle/components/season-folders/SeasonFolderShortcut";
import { formatDateTimeFromIso } from "@CoreBundle/format-utils";
import { App, Button, Descriptions, Modal, Space, Tag, Tooltip } from "antd";
import {
    DownloadOutlined,
    EditOutlined,
    ExclamationCircleFilled,
    FolderAddOutlined,
    FolderOpenOutlined,
    PauseCircleOutlined,
    SwapOutlined
} from "@ant-design/icons";
import React from "react";
import {
    DOWNLOAD_FILE_STATUS_CATALOG,
    DOWNLOAD_REMOVED_TAG,
    DOWNLOAD_STATE_CATALOG,
    REJECTED_STATES,
    describeDownloadResult,
} from "@AnimeBundle/components/downloads/downloadCatalogs";

// Seconds: the server messages are full sentences
const ACTION_MESSAGE_DURATION = 5;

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
 * Whether the file of the completed download is on disk, with the meaning in the tooltip
 */
function FileStatusTag({ status }) {
    const config = DOWNLOAD_FILE_STATUS_CATALOG[status];
    return (
        <Tooltip title={config?.description}>
            <Tag color={config?.color} icon={config?.icon}>{config?.text ?? status}</Tag>
        </Tooltip>
    );
}

/**
 * "Removed" with the date of the mark: the download was marked as removed in the library check, the meaning is in
 * the tooltip
 */
function RemovedTag({ removedAt }) {
    return (
        <Space size={[6, 4]} wrap>
            <Tooltip title={DOWNLOAD_REMOVED_TAG.description}>
                <Tag color={DOWNLOAD_REMOVED_TAG.color} icon={DOWNLOAD_REMOVED_TAG.icon} style={{ marginInlineEnd: 0 }}>
                    {DOWNLOAD_REMOVED_TAG.text}
                </Tag>
            </Tooltip>
            <span>{formatDateTimeFromIso(removedAt)}</span>
        </Space>
    );
}

/**
 * Button of the season folder of the download's anime (its trigger tracker), from the lookup done when the details
 * open: "Associate folder" when the anime has none, "Edit association" when it has one. When the lookup failed, the
 * button looks the season folder up again on click and opens the dialog in the right mode.
 */
function SeasonFolderButton({ trigger, lookup, checking, onOpen, onCheckAndOpen }) {
    const trackerLabel = TRACKER_CATALOG[trigger.tracker]?.label ?? trigger.tracker;
    switch (lookup.status) {
        case "none":
            return (
                <Tooltip title={`The ${trackerLabel} anime ${trigger.tracker_id} has no season folder: choose its folder and offset`}>
                    <Button size="small" icon={<FolderAddOutlined />} onClick={() => onOpen(null)}>
                        Associate folder
                    </Button>
                </Tooltip>
            );
        case "found":
            return (
                <Tooltip title={`Season folder: ${lookup.season.folder}, offset ${formatOffset(lookup.season.episode_offset ?? 0)}`}>
                    <Button size="small" icon={<EditOutlined />} onClick={() => onOpen(lookup.season)}>
                        Edit association
                    </Button>
                </Tooltip>
            );
        case "error":
            return (
                <Tooltip title={`${lookup.error} Click to check again.`}>
                    <Button size="small" icon={<FolderOpenOutlined />} loading={checking} onClick={onCheckAndOpen}>
                        Season folder...
                    </Button>
                </Tooltip>
            );
        default:
            return (
                <Button size="small" icon={<FolderOpenOutlined />} loading disabled>
                    Season folder
                </Button>
            );
    }
}

/**
 * Details of a download, with its retry and provider switch actions, and the season folder of its anime: a download
 * with a trigger tracker offers "Associate folder" or "Edit association" (looked up when the details open), which
 * opens SeasonFolderModal for that tracker and anime. A download without a trigger tracker shows no such button.
 *
 * A completed download also shows "File on disk" (the top-level "file_status" of the answer): on disk, partial (Retry
 * resumes it), missing, or unknown when the library is unreachable. A download that is not completed has none.
 * A download marked as removed in the library check ("download.removed_at") shows "Removed" with the date of the
 * mark: its file is gone on purpose and the same episode is not downloaded again by itself.
 *
 * @param {() => void} [onChanged] after a season folder was created or edited from here (the downloads moved)
 */
export default function DownloadDetailModal({ open, setOpen, selectedId, onChanged }) {
    const [loading, setLoading] = React.useState(true);
    const { message, modal } = App.useApp();
    const [data, setData] = React.useState(null);
    // Bumped after a season folder change: the lookup runs again, so the button label follows
    const [lookupToken, setLookupToken] = React.useState(0);
    const api = useBackendApi();

    const fetchData = React.useCallback(() => api
        .withErrorHandling()
        .downloads()
        .getId(selectedId)
        .then(res => setData(res.data)), [selectedId, api]);

    // Primitives, not the download: a reload of the details (after a retry) must not look the season folder up again
    const trigger = triggerTrackerOf(data?.download);
    const triggerTracker = trigger?.tracker ?? null;
    const triggerId = trigger?.tracker_id ?? null;
    const seasonLookup = useSeasonFolderLookup(open ? triggerTracker : null, open ? triggerId : null, lookupToken);

    const onSeasonFolderApplied = React.useCallback(() => {
        setLookupToken(token => token + 1);
        // The folder, the file and the episode of the download may have changed
        fetchData().catch(() => {});
        onChanged?.();
    }, [fetchData, onChanged]);

    const seasonFolderDialog = useSeasonFolderDialog({ onApplied: onSeasonFolderApplied });

    // Runs a retry or a provider switch: withLoadingMessage shows progress and any error (a 409 explains why it was
    // refused), then the outcome replaces its generic success message (same key). The details are reloaded after a
    // refusal too, because the state shown may be stale.
    const runAction = React.useCallback((key, loadingContent, call) => call(api
        .withLoadingMessage({ key, loadingContent, successContent: 'Done', duration: ACTION_MESSAGE_DURATION })
        .downloads())
        .then(res => {
            const { type, content } = describeDownloadResult(res.data);
            message.open({ key, type, content, duration: ACTION_MESSAGE_DURATION });
        })
        .catch(() => {})
        .finally(() => fetchData().catch(() => {})), [api, message, fetchData]);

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

    const onSwitchProviderOpen = React.useCallback(() => {
        if (!data) {
            return;
        }
        modal.confirm({
            icon: <ExclamationCircleFilled />,
            title: 'Switch provider and download?',
            content: `From now on the series follows ${data.download.provider}, and episode ${data.download.original_episode ?? data.download.episode} is downloaded from this page.`,
            onOk: () => runAction('download-switch-provider-loader', 'Switching provider...', downloads => downloads.switchProvider(data.download.id)),
        });
    }, [data, modal, runAction]);

    const afterOpenChange = React.useCallback(opened => {
        if (!opened) {
            setLoading(true);
            setData(null);
            return;
        }
        setLoading(true);
        fetchData()
            .catch(() => {})
            .finally(() => setLoading(false));
    }, [fetchData]);

    const state = data?.download.state;
    const isRejected = REJECTED_STATES.includes(state);
    // Running (true) cannot be retried; null means unknown (library busy): the server decides
    const canRetry = Boolean(data) && data.running !== true && !isRejected;
    const retryTooltip = data?.running === true
        ? 'The episode is being downloaded right now'
        : isRejected
            ? 'Rejected downloads cannot be retried'
            : 'Retry download';

    const items = React.useMemo(() => {
        if (!data) {
            return [];
        }

        const attempts = data.attempts || [];
        const lastAttempt = attempts.at(-1);
        // An automatic retry is pending when the last attempt is still queued with a due time
        const pendingRetry = lastAttempt?.state === "created" && lastAttempt.scheduled_at ? lastAttempt : null;
        const lastError = lastAttemptError(attempts);
        const worker = attempts.findLast(a => a.worker)?.worker;
        const stateConfig = DOWNLOAD_STATE_CATALOG[data.download.state];

        const baseItems = [
            {
                key: 1,
                label: 'Episode URL',
                children: data.download.episode_url,
                span: 10,
            },
            {
                key: 2,
                label: 'Download URL',
                children: data.download.download_url,
                span: 10,
            },
            {
                key: 3,
                label: 'Folder',
                children: data.download.folder,
                span: 4,
            },
            {
                key: 4,
                label: 'File',
                children: data.download.file,
                span: 6,
            },
            {
                key: 5,
                label: 'Episode',
                children: data.download.episode,
                span: 2,
            },
            {
                key: 6,
                label: 'State',
                // "downloading" without a worker running it: the user may retry it
                children: data.interrupted
                    ? <Tag color="warning" icon={<PauseCircleOutlined />}>Interrupted</Tag>
                    : <Tag color={stateConfig?.color} icon={stateConfig?.icon}>{stateConfig?.text ?? data.download.state}</Tag>,
                span: 4,
            },
            {
                key: 7,
                label: 'Created',
                children: formatDateTimeFromIso(data.download.created),
                span: 4,
            },
            {
                key: 8,
                label: 'Started',
                children: formatDateTimeFromIso(data.download.started, "Not started"),
                span: 5,
            },
            {
                key: 9,
                label: 'Completed',
                children: formatDateTimeFromIso(data.download.completed, "Not completed"),
                span: 5,
            },
            data.file_status && {
                key: 'file_status',
                label: 'File on disk',
                children: <FileStatusTag status={data.file_status} />,
                span: 4,
            },
            data.download.removed_at && {
                key: 'removed_at',
                label: 'Removed',
                children: <RemovedTag removedAt={data.download.removed_at} />,
                span: 4,
            },
            {
                key: 10,
                label: 'Attempts',
                children: attempts.length,
                span: 2,
            },
            pendingRetry && {
                key: 11,
                label: 'Next automatic retry',
                children: `${formatDateTimeFromIso(pendingRetry.scheduled_at)} (retry #${pendingRetry.retry_index})`,
                span: 4,
            },
            worker && {
                key: 12,
                label: 'Worker',
                children: worker,
                span: 4,
            },
            lastError && {
                key: 13,
                label: 'Last error',
                children: lastError,
                span: 10,
            },
        ].filter(Boolean);

        // Dynamically iterates trackers map (es. myanimelist, anilist, etc.)
        const trackerItems = Object.values(data.download.trackers || {}).map((t) => {
            const config = TRACKER_CATALOG[t.tracker];
            const label = config?.label ?? t.tracker;
            const url = config ? config.buildAnimeUrl(t.tracker_id) : `#`;

            return {
                key: `tracker_${t.tracker}_${t.tracker_id}`,
                label: label,
                children: (
                    <ExternalTitleLink
                        id={t.tracker_id}
                        url={url}
                        fetchTitle={t.tracker_id ? () => api.tracker().animeTitle(t.tracker, t.tracker_id) : null}
                    />
                ),
                span: 5,
            };
        });

        return [...baseItems, ...trackerItems];
    }, [data, api]);

    return (
        <>
            <Modal
                title={
                    <Space wrap>
                        <span>Download details</span>
                        <Tooltip title={retryTooltip}>
                            <Button
                                type="primary"
                                onClick={onRetryOpen}
                                icon={<DownloadOutlined />}
                                size="small"
                                disabled={!canRetry}
                            />
                        </Tooltip>
                        {state === "rejected_provider" && (
                            <Button
                                onClick={onSwitchProviderOpen}
                                icon={<SwapOutlined />}
                                size="small"
                            >
                                Switch provider and download
                            </Button>
                        )}
                        {trigger && (
                            <SeasonFolderButton
                                trigger={trigger}
                                lookup={seasonLookup}
                                checking={seasonFolderDialog.checking !== null}
                                onOpen={season => seasonFolderDialog.openDialog(trigger.tracker, trigger.tracker_id, season)}
                                onCheckAndOpen={() => seasonFolderDialog.checkAndOpen(trigger.tracker, trigger.tracker_id)}
                            />
                        )}
                    </Space>
                }
                footer={null}
                loading={loading}
                open={open}
                afterOpenChange={afterOpenChange}
                onCancel={() => setOpen(false)}
                destroyOnHidden
            >
                <Descriptions column={10} layout="vertical" items={items} />
            </Modal>
            {/* A sibling of the details, not part of their content (destroyed when they close) */}
            {seasonFolderDialog.dialog}
        </>
    );
}
