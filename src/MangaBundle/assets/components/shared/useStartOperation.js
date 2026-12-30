import { useActivities } from "@CoreBundle/components/activity/ActivityProvider";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import React from "react";

/**
 * Starts an operation of the worker, which the panel in the header then shows. The reason of a refusal (the folder is not
 * there) is in a message.
 *
 * @returns {(request: (api: MangaBundleAPI) => Promise<*>) => Promise<boolean>} a stable function; its answer tells
 *          whether the operation was queued
 */
export default function useStartOperation() {
    const api = useBackendApi();
    const { refresh } = useActivities();

    return React.useCallback(request => request(api.withErrorHandling()).then(() => {
        refresh();
        return true;
    }, () => false), [api, refresh]);
}
