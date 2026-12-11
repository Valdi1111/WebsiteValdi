import {
    CheckCircleOutlined,
    ClockCircleOutlined,
    CloseCircleOutlined,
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
