import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { isActive } from "@CoreBundle/components/activity/activities";
import { useActivities, useActivity, useActivityChange } from "@CoreBundle/components/activity/ActivityProvider";
import { Button } from "antd";
import React from "react";

/**
 * "Sync": reads the list of a tracker again, for the admins. It is off while a refresh of that list waits or runs, and the
 * panel in the header shows how the refresh goes.
 *
 * The icon and the text are its props, as for a Button: the toolbar of a table keeps only the icon on a phone.
 *
 * @param {string} tracker another tracker is another list: it needs another `key`
 * @param {() => void} onEnd a refresh of the list ended, whoever started it
 */
export default function SyncListButton({ tracker, onEnd, ...props }) {
    const api = useBackendApi();
    const { refresh: refreshActivities } = useActivities();
    const refreshKey = `anime.list_refresh.${tracker}`;
    const syncing = isActive(useActivity(refreshKey));
    useActivityChange(refreshKey, onEnd, true);

    const sync = () => {
        api.withErrorHandling()
            .listAnime()
            .refresh(tracker)
            // The message of an error is already shown
            .then(() => refreshActivities(), () => {});
    };

    return <Button type="primary" loading={syncing} disabled={syncing} onClick={sync} {...props} />;
}
