import { useDetailDrawer } from "@AnimeBundle/components/detail/DetailDrawerContext";
import { DOWNLOAD_STATE_CATALOG } from "@AnimeBundle/components/downloads/downloadCatalogs";
import { useDownloadFailureListener } from "@AnimeBundle/components/downloads/live/DownloadsLiveContext";
import useIsAnimeAdmin from "@AnimeBundle/components/useIsAnimeAdmin";
import { App, Button, Tag, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * The key of the notification of a download: one notification per download, a new failure of the same download
 * replaces it
 *
 * @param {number} id
 */
function notificationKey(id) {
    return `anime-download-failed-${id}`;
}

/**
 * The body of a failure notification: what gave up (the title of its trigger anime, else its file, else
 * "Download #id"), its episode, its state now, and the error
 *
 * @param {import("./DownloadsLiveContext").DownloadFailure} failure
 */
function FailureDescription({ failure }) {
    const state = DOWNLOAD_STATE_CATALOG[failure.state];
    return (
        <>
            <div style={{ wordBreak: "break-word" }}>
                <Text strong>{failure.title || failure.file || `Download #${failure.id}`}</Text>
                {failure.episode !== null && failure.episode !== undefined && failure.episode !== "" && (
                    <Text type="secondary"> · Episode {failure.episode}</Text>
                )}
            </div>
            {failure.state && (
                <Tag color={state?.color} icon={state?.icon} style={{ marginInlineEnd: 0, marginBlock: 4 }}>
                    {state?.text ?? failure.state}
                </Tag>
            )}
            {failure.error && (
                <div style={{ wordBreak: "break-word" }}>
                    <Text type="danger">{failure.error}</Text>
                </div>
            )}
        </>
    );
}

/**
 * Tells the anime admins, with an antd notification (the app's App.useApp(), like the messages of the app), each
 * download that gives up: no automatic retry left, or refused for a file collision (the failures topic of
 * DownloadsLiveProvider). Renders nothing itself.
 *
 * - **Content:** "Download gave up", then the title of the trigger anime (else the file, else "Download #id"), the
 *   episode, the state now, and the error; an "Open" button closes the notification and opens the download detail
 *   (openDetail: stacked above a detail already open, which "Back" shows again).
 * - **One per download:** the notification key is the download id, so a second failure of the same download
 *   replaces its notification instead of adding one. It stays until it is closed or opened: a failure needs an
 *   action, and the admin may be away from the tab (antd stacks the notifications when there are many).
 * - **Admins only:** the provider subscribes to the failures topic only for anime admins; this checks the role again,
 *   so nothing is ever shown to the other users.
 *
 * Mounted in App INSIDE DetailDrawerProvider (it needs useDetailDrawer), as a sibling of the routes. The notification
 * itself is rendered by antd's App, outside the router and the anime contexts: its button only calls openDetail,
 * which it closes over.
 */
export default function DownloadFailureNotifier() {
    const { notification } = App.useApp();
    const { openDetail } = useDetailDrawer();
    const isAdmin = useIsAnimeAdmin();

    useDownloadFailureListener(failure => {
        if (!isAdmin) {
            return;
        }
        const id = Number(failure.id);
        const key = notificationKey(id);
        notification.error({
            key,
            title: "Download gave up",
            description: <FailureDescription failure={failure} />,
            actions: (
                <Button
                    type="primary"
                    size="small"
                    onClick={() => {
                        notification.destroy(key);
                        openDetail({ type: "download", id });
                    }}
                >
                    Open
                </Button>
            ),
            duration: false,
        });
    });

    return null;
}
