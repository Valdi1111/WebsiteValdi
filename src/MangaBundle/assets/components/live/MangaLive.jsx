import { operationsTopic } from "@CoreBundle/components/activity/activities";
import ActivityProvider from "@CoreBundle/components/activity/ActivityProvider";
import LiveProvider from "@CoreBundle/components/live/LiveProvider";
import { CHANGES_TOPIC } from "@MangaBundle/components/live/liveTopics";
import useIsMangaAdmin from "@MangaBundle/components/useIsMangaAdmin";
import React from "react";

const ADMIN_TOPICS = [CHANGES_TOPIC, operationsTopic('manga')];

/**
 * The live updates of the manga and, for the admins, the operations of the worker: around the layouts, so that the header
 * has them too and the reader opens no connection.
 */
export default function MangaLive({ children }) {
    const isAdmin = useIsMangaAdmin();

    return <LiveProvider topics={isAdmin ? ADMIN_TOPICS : CHANGES_TOPIC}>
        <ActivityProvider site="manga" enabled={isAdmin}>{children}</ActivityProvider>
    </LiveProvider>;
}
