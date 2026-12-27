import {
    CheckCircleOutlined,
    ClockCircleOutlined,
    CloseCircleOutlined,
    DeleteOutlined,
    DisconnectOutlined,
    HourglassOutlined,
    MinusCircleOutlined,
    StopOutlined,
    SyncOutlined
} from "@ant-design/icons";
import React from "react";

/**
 * Unified catalog for episode download states (tags & filters), shared by the downloads table and modals
 */
export const DOWNLOAD_STATE_CATALOG = {
    created: { text: "Created", color: "default", icon: <ClockCircleOutlined /> },
    downloading: { text: "Downloading", color: "processing", icon: <SyncOutlined spin /> },
    completed: { text: "Completed", color: "success", icon: <CheckCircleOutlined /> },
    // No download link on the episode page yet: an automatic retry looks for it hourly for 24 h
    error_starting: { text: "Waiting for Link", color: "warning", icon: <HourglassOutlined /> },
    error_downloading: { text: "Error Downloading", color: "error", icon: <CloseCircleOutlined /> },
    // Stopped by an admin: only "Retry" starts it again
    cancelled: { text: "Cancelled", color: "default", icon: <MinusCircleOutlined /> },
    // The series follows another provider: "Switch provider and download" accepts it
    rejected_provider: { text: "Rejected (Provider)", color: "magenta", icon: <StopOutlined /> },
    // The file name belongs to another download
    rejected_collision: { text: "Rejected (Collision)", color: "magenta", icon: <StopOutlined /> },
};

export const REJECTED_STATES = ["rejected_provider", "rejected_collision"];

/**
 * Whether the file of a completed download is on disk (the "file_status" of the downloads table rows, of the
 * download details and of the library check records). Null for a download that is not completed: it has no file
 * to look for yet.
 */
export const DOWNLOAD_FILE_STATUS_CATALOG = {
    present: {
        text: "On disk",
        color: "success",
        icon: <CheckCircleOutlined />,
        description: "The file of the download is on disk, in its folder and with its name.",
    },
    partial: {
        text: "Partial",
        color: "orange",
        icon: <HourglassOutlined />,
        description: "Only partial download pieces (.part, ...) are on disk, not the finished file: Retry in the download details resumes the download.",
    },
    missing: {
        text: "File missing",
        color: "red",
        icon: <CloseCircleOutlined />,
        description: "The download is completed, but its file is not on disk with its folder and name: it was moved, renamed or deleted. The Library check page looks for it.",
    },
    unknown: {
        text: "Library unreachable",
        color: "default",
        icon: <DisconnectOutlined />,
        description: "The library could not be read, so it is unknown whether the file is on disk.",
    },
};

/**
 * The "removed" mark of a download (its "removed_at" is set): the file is gone on purpose. Shown next to the file
 * status in the downloads table, the download details and the library check.
 */
export const DOWNLOAD_REMOVED_TAG = {
    text: "Removed",
    color: "purple",
    icon: <DeleteOutlined />,
    description: "Marked as removed in the library check: the file is gone on purpose; the same episode is not downloaded again by itself. Redownload it from the library check.",
};

/**
 * Providers of the episode pages (tags & filters)
 */
export const PROVIDER_CATALOG = {
    animeworld: { text: "AnimeWorld", color: "volcano" },
    animeunity: { text: "AnimeUnity", color: "purple" },
};

/**
 * Trackers of the downloads (tags & filters); labels and urls are in TRACKER_CATALOG
 */
export const TRACKER_TAG_CATALOG = {
    myanimelist: { text: "MyAnimeList", color: "blue" },
    anilist: { text: "AniList", color: "geekblue" },
};

/**
 * What a download request, a retry, a provider switch or a cancellation did to one episode (the "outcome" of each result): "type" is
 * the message type of describeDownloadResult; "color" and "description" make the tag (and its tooltip) of the rows of
 * the "Add download" drawer, where a preview shows what the download would do
 */
export const DOWNLOAD_OUTCOME_CATALOG = {
    created: {
        text: "Queued",
        type: "success",
        color: "blue",
        description: "A new download is queued.",
    },
    waiting_link: {
        text: "Waiting for link",
        type: "warning",
        color: "gold",
        description: "The page has no download link yet: the download is saved and an automatic retry looks for the link hourly for 24 h.",
    },
    retried: {
        text: "Queued again",
        type: "success",
        color: "geekblue",
        description: "The existing download (failed, cancelled, interrupted, queued with an older page, or with its file missing) is queued again.",
    },
    redownload: {
        text: "Downloading again (file replaced)",
        type: "success",
        color: "volcano",
        description: "The provider republished the episode: the completed download is queued again and its file on disk is replaced.",
    },
    already_queued: {
        text: "Already queued",
        type: "info",
        color: "default",
        description: "Already queued with the same page: nothing to do.",
    },
    already_downloaded: {
        text: "Already downloaded",
        type: "info",
        color: "green",
        description: "Already downloaded with the same page: nothing to do.",
    },
    in_progress: {
        text: "Downloading right now",
        type: "info",
        color: "cyan",
        description: "A worker is downloading it right now: nothing to do.",
    },
    cancelled: {
        text: "Cancelled",
        type: "success",
        color: "default",
        description: "The download was stopped: only \"Retry\" starts it again.",
    },
    rejected_provider: {
        text: "Rejected (other provider)",
        type: "warning",
        color: "magenta",
        description: "Refused: the series follows another provider. Saving records the refusal; \"Switch provider and download\" in its details then starts it.",
    },
    rejected_collision: {
        text: "Rejected (file name taken)",
        type: "warning",
        color: "magenta",
        description: "Refused: the computed file name belongs to another download. Saving records the refusal.",
    },
};

/**
 * Message type and text of one {outcome, message, download} result
 */
export function describeDownloadResult({ outcome, message }) {
    const config = DOWNLOAD_OUTCOME_CATALOG[outcome];
    const text = config?.text ?? outcome;
    return {
        type: config?.type ?? "info",
        content: message ? `${text}: ${message}` : text,
    };
}
