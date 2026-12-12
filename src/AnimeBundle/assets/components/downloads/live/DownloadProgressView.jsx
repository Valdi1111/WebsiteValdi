import { useDownloadProgress, useDownloadsLive } from "@AnimeBundle/components/downloads/live/DownloadsLiveContext";
import { PROGRESS_STALE_AFTER } from "@AnimeBundle/components/downloads/live/downloadProgressStore";
import { DetailDescriptions, DetailSection } from "@CoreBundle/components/detail/DetailDrawer";
import { Progress, Tooltip, Typography, theme } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * The live progress of a running download, from the progress store (useDownloadProgress): a compact version for the
 * downloads table and a full one for the download detail. Each reads ONE download, so a progress update re-renders
 * only the cell or the section that shows it.
 */

/**
 * @typedef {import("./downloadProgressStore").DownloadProgress} DownloadProgress
 */

const STALE_SECONDS = Math.round(PROGRESS_STALE_AFTER / 1000);

/** Whether a value of the progress is given */
function given(value) {
    return value !== null && value !== undefined && value !== "";
}

/**
 * The total size as shown: "~" before an estimated one (fragmented downloads)
 *
 * @param {DownloadProgress} progress
 * @returns {?string}
 */
export function formatTotal(progress) {
    if (!given(progress.total)) {
        return null;
    }
    return progress.estimated ? `~${progress.total}` : progress.total;
}

/**
 * "frag 10/80" (or "frag 10" without a count), null without a fragment
 *
 * @param {DownloadProgress} progress
 * @returns {?string}
 */
function formatFragments(progress) {
    if (!given(progress.fragment)) {
        return null;
    }
    return given(progress.fragments) ? `frag ${progress.fragment}/${progress.fragments}` : `frag ${progress.fragment}`;
}

/**
 * The percentage as shown, one decimal at most ("42.3%"); null when unknown
 *
 * @param {?number} percent
 * @returns {?string}
 */
function formatPercent(percent) {
    return typeof percent === "number" ? `${Math.round(percent * 10) / 10}%` : null;
}

/**
 * The short line under the bar of the table: the speed and the time left, or "frag i/n" when only the fragments are
 * known; the size downloaded so far comes first when there is no percentage
 *
 * @param {DownloadProgress} progress
 * @returns {string}
 */
export function formatProgressSummary(progress) {
    const parts = [];
    if (typeof progress.percent !== "number" && given(progress.downloaded)) {
        parts.push(progress.downloaded);
    }
    if (given(progress.speed)) {
        parts.push(progress.speed);
    }
    if (given(progress.eta)) {
        parts.push(`ETA ${progress.eta}`);
    }
    if (!given(progress.speed) && !given(progress.eta)) {
        const fragments = formatFragments(progress);
        if (fragments) {
            parts.push(fragments);
        }
    }
    return parts.join(" · ");
}

/**
 * The whole progress on one line, as the server logs it: "42.3% of ~350.00MiB at 2.00MiB/s, ETA 01:23 (frag 10/80)"
 *
 * @param {DownloadProgress} progress
 * @returns {string}
 */
export function formatProgressLine(progress) {
    let text = formatPercent(progress.percent) ?? progress.downloaded ?? "?";
    const total = formatTotal(progress);
    if (total) {
        text += ` of ${total}`;
    }
    if (given(progress.speed)) {
        text += ` at ${progress.speed}`;
    }
    if (given(progress.eta)) {
        text += `, ETA ${progress.eta}`;
    }
    const fragments = formatFragments(progress);
    if (fragments) {
        text += ` (${fragments})`;
    }
    return text;
}

/**
 * A bar for "running, amount unknown": antd's Progress has no indeterminate mode, so a full bar in a pale color with
 * the "active" shimmer stands for it (paler than a real bar, so it never reads as 100%)
 *
 * @param {'small'|'medium'} size
 */
function IndeterminateBar({ size }) {
    const { token } = theme.useToken();
    return (
        <Progress
            percent={100}
            status="active"
            showInfo={false}
            size={size}
            strokeColor={token.colorPrimaryBorder}
            aria-label="Downloading, progress unknown"
        />
    );
}

/**
 * The bar of a progress: the percentage when known and fresh; indeterminate when the percentage is unknown, when the
 * progress is stale, or when none was received yet (`progress` null); 100% "success" for the final line
 *
 * @param {?DownloadProgress} progress
 * @param {boolean} stale
 * @param {'small'|'medium'} size
 */
function ProgressBar({ progress, stale, size }) {
    if (!progress || stale || typeof progress.percent !== "number") {
        return <IndeterminateBar size={size} />;
    }
    const percent = Math.min(100, Math.max(0, progress.percent));
    return (
        <Progress
            percent={percent}
            status={progress.finished ? "success" : "active"}
            size={size}
            format={() => formatPercent(percent)}
        />
    );
}

/**
 * The progress of a "downloading" row of the downloads table, under its state tag: a small bar (the percentage, or
 * indeterminate when unknown or stale) and a short line (speed and time left, "frag i/n" when only the fragments are
 * known; "Finishing..." after the final line; "No update for a while" when stale). The whole line, with the total
 * ("~" when estimated), is in the tooltip.
 *
 * Nothing until a first progress arrives: the table rows do not tell whether a "downloading" download is really
 * running or was interrupted (its worker died), and an endless bar would make an interrupted one look alive. A
 * running download sends its progress within a second.
 *
 * @param {number} id the download
 */
export function DownloadProgressInline({ id }) {
    const { progress, stale } = useDownloadProgress(id);
    if (!progress) {
        return null;
    }
    const text = stale
        ? "No update for a while"
        : progress.finished ? "Finishing..." : formatProgressSummary(progress);
    const tooltip = stale
        ? <>No progress received for {STALE_SECONDS} s: the worker may be busy, or the download stopped. Last known: {formatProgressLine(progress)}</>
        : formatProgressLine(progress);
    return (
        <Tooltip title={tooltip}>
            <div style={{ width: 170, marginTop: 4, lineHeight: 1.2 }}>
                <ProgressBar progress={progress} stale={stale} size="small" />
                {text && (
                    <Text type="secondary" style={{ fontSize: 12, whiteSpace: "nowrap" }}>{text}</Text>
                )}
            </div>
        </Tooltip>
    );
}

/**
 * The "Progress" section of the detail of a running download (the detail shows it only for a "downloading" download
 * that is not interrupted): a full bar (the percentage with one decimal, indeterminate when unknown, stale or not
 * received yet), a status line, and the known values: percentage, size downloaded, total ("~" when estimated), speed,
 * time left, fragments. When the progress is stale or the live updates are not connected, the line says so and the
 * last known values stay shown.
 *
 * @param {number} id the download
 */
export function DownloadProgressPanel({ id }) {
    const { progress, stale } = useDownloadProgress(id);
    const { connected } = useDownloadsLive();

    // The line under the bar, and whether it is a warning
    let status = null;
    let warning = false;
    if (!progress) {
        status = connected
            ? "Waiting for the first progress update."
            : "Live updates are not connected: the progress cannot be shown.";
        warning = !connected;
    } else if (stale) {
        status = `No progress received for ${STALE_SECONDS} s: the worker may be busy, or the download stopped. Last known values below.`;
        warning = true;
    } else if (!connected) {
        status = "Live updates are not connected: these values may be out of date.";
        warning = true;
    } else if (progress.finished) {
        status = "Downloaded: finishing (post-processing and saving the result).";
    }

    const total = progress ? formatTotal(progress) : null;
    const items = progress ? [
        typeof progress.percent === "number" && {
            key: "percent",
            label: "Progress",
            children: formatPercent(progress.percent),
        },
        given(progress.downloaded) && {
            key: "downloaded",
            label: "Downloaded",
            children: progress.downloaded,
        },
        total && {
            key: "total",
            label: progress.estimated
                ? <Tooltip title="Estimated by yt-dlp from the fragments downloaded so far">Total size</Tooltip>
                : "Total size",
            children: total,
        },
        given(progress.speed) && {
            key: "speed",
            label: "Speed",
            children: progress.speed,
        },
        given(progress.eta) && {
            key: "eta",
            label: "Time left",
            children: progress.eta,
        },
        given(progress.fragment) && {
            key: "fragments",
            label: "Fragments",
            children: given(progress.fragments) ? `${progress.fragment} / ${progress.fragments}` : progress.fragment,
        },
    ].filter(Boolean) : [];

    return (
        <DetailSection title="Progress">
            {/* Apart from the values below it */}
            <div style={{ marginBottom: 12 }}>
                <ProgressBar progress={progress} stale={stale} size="medium" />
            </div>
            {status && (
                <Text type={warning ? "warning" : "secondary"} style={{ display: "block", marginBottom: 8 }}>
                    {status}
                </Text>
            )}
            {items.length > 0 && <DetailDescriptions items={items} />}
            {/* The rest of the detail follows without a title of its own */}
            <div style={{ height: 16 }} />
        </DetailSection>
    );
}
