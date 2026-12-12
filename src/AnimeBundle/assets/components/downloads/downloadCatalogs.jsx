import {
    CheckCircleOutlined,
    ClockCircleOutlined,
    CloseCircleOutlined,
    DeleteOutlined,
    DisconnectOutlined,
    HourglassOutlined,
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
 * What a download request, a retry or a provider switch did to one episode (the "outcome" of each result)
 */
export const DOWNLOAD_OUTCOME_CATALOG = {
    created: { text: "Queued", type: "success" },
    waiting_link: { text: "Waiting for link", type: "warning" },
    retried: { text: "Queued again", type: "success" },
    redownload: { text: "Downloading again (file replaced)", type: "success" },
    already_queued: { text: "Already queued", type: "info" },
    already_downloaded: { text: "Already downloaded", type: "info" },
    in_progress: { text: "Downloading right now", type: "info" },
    rejected_provider: { text: "Rejected (other provider)", type: "warning" },
    rejected_collision: { text: "Rejected (file name taken)", type: "warning" },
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
