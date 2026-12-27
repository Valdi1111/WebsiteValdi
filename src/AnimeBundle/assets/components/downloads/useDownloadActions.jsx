import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { useDetailDrawer } from "@AnimeBundle/components/detail/DetailDrawerContext";
import { describeDownloadResult } from "@AnimeBundle/components/downloads/downloadCatalogs";
import { libraryPath } from "@AnimeBundle/components/libraryPaths";
import { ExclamationCircleFilled } from "@ant-design/icons";
import { App, Checkbox, Space, Typography } from "antd";
import React from "react";

const { Text } = Typography;

// Seconds: the server messages are full sentences
const ACTION_MESSAGE_DURATION = 5;

/**
 * Whether a download can be cancelled: queued, being downloaded (or interrupted), or waiting for an automatic retry
 *
 * @param {string} state
 * @param {boolean} retryPending an automatic retry is scheduled
 */
export function isCancellable(state, retryPending) {
    return state === "created" || state === "downloading" || retryPending;
}

/**
 * Cancel and delete a download (admins), shared by its detail and by the menu of its row: a confirmation, then a
 * loading message that becomes the outcome, or the reason of the refusal. Both count as a download change
 * (notifyDownloadsChanged), and a deleted download leaves the detail drawer.
 *
 * @param {() => void} [onStale] what is shown is out of date: the download was cancelled, or an action was refused
 * @returns {{
 *     confirmCancel: (id: number, name: string) => void,
 *     confirmDelete: (download: {id: number, library: string, folder: ?string, file: ?string, file_status: ?string}, name: string) => void,
 * }} name: the anime and the episode, shown in the confirmation
 */
export default function useDownloadActions(onStale) {
    const api = useBackendApi();
    const { message, modal } = App.useApp();
    const { notifyDownloadsChanged, requestPendingCheck, removeDetail } = useDetailDrawer();

    const run = React.useCallback((key, loadingContent, call, onDone) => call(api
        .withLoadingMessage({ key, loadingContent, successContent: "Done", duration: ACTION_MESSAGE_DURATION })
        .downloads())
        .then(res => {
            notifyDownloadsChanged();
            onDone(res, notice => message.open({ key, duration: ACTION_MESSAGE_DURATION, ...notice }));
        }, err => {
            // The reason is already shown; it may be an operation waiting for its recovery
            if (err?.response?.status === 409) {
                requestPendingCheck();
            }
            onStale?.();
        }), [api, message, notifyDownloadsChanged, requestPendingCheck, onStale]);

    const confirmCancel = React.useCallback((id, name) => {
        modal.confirm({
            icon: <ExclamationCircleFilled />,
            title: "Cancel this download?",
            content: (
                <Space orientation="vertical" size={4}>
                    <Text strong>{name}</Text>
                    <span>It stops, its partial files are deleted, and nothing starts it again by itself: only "Retry" does.</span>
                </Space>
            ),
            okText: "Cancel download",
            okButtonProps: { danger: true },
            cancelText: "Keep it",
            onOk: () => run("download-cancel-loader", "Cancelling download...", downloads => downloads.cancel(id),
                (res, notify) => {
                    notify(describeDownloadResult(res.data));
                    onStale?.();
                }),
        });
    }, [modal, run, onStale]);

    const confirmDelete = React.useCallback((download, name) => {
        let deleteFile = false;
        // Only the file of a completed download is looked for ("file_status"). A queued one may have a file too: the old
        // one of a redownload
        const mayHaveFile = download.file && download.file_status !== "missing";
        modal.confirm({
            icon: <ExclamationCircleFilled />,
            title: "Delete this download?",
            content: (
                <Space orientation="vertical" size={8}>
                    <Text strong>{name}</Text>
                    <span>
                        Its record and its attempts are deleted, with any partial file. The episode is not downloaded
                        again by itself: add it by hand if you want it back.
                    </span>
                    {mayHaveFile && (
                        <>
                            <span>If its file stays on the disk, adding the episode again may use it instead of downloading a new one.</span>
                            <Checkbox onChange={event => { deleteFile = event.target.checked; }}>
                                Delete the file from the disk too
                                <Text type="secondary" style={{ display: "block", wordBreak: "break-all" }}>
                                    {libraryPath(download.library, download.folder, download.file)}
                                </Text>
                            </Checkbox>
                        </>
                    )}
                </Space>
            ),
            okText: "Delete",
            okButtonProps: { danger: true },
            onOk: () => run("download-delete-loader", "Deleting download...", downloads => downloads.delete(download.id, deleteFile),
                (res, notify) => {
                    notify({ type: "success", content: "Download deleted" });
                    removeDetail({ type: "download", id: download.id });
                }),
        });
    }, [modal, run, removeDetail]);

    return { confirmCancel, confirmDelete };
}
