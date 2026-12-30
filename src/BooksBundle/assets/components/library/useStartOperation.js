import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { errorDetail } from "@CoreBundle/api-utils";
import { useActivities } from "@CoreBundle/components/activity/ActivityProvider";
import { App } from "antd";
import React from "react";

/**
 * Starts an operation of the worker, which the panel in the header then shows. When the request fails, a message says why,
 * also when there was no answer (withErrorHandling() says nothing then).
 *
 * @returns {(request: (api: BooksBundleAPI) => Promise<*>) => Promise<boolean>} a stable function; its answer tells
 *          whether the operation was queued
 */
export default function useStartOperation() {
    const api = useBackendApi();
    const { refresh } = useActivities();
    const { message } = App.useApp();

    return React.useCallback(request => request(api).then(() => {
        refresh();
        return true;
    }, err => {
        message.error(errorDetail(err));
        return false;
    }), [api, refresh, message]);
}
