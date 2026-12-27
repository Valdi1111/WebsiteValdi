import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import React from "react";

/** How often the state of an operation is asked for, while it waits or runs (ms) */
const REFRESH = 2000;

/** @param {?Object} operation Scan or ReleaseCheck */
export const isActive = operation => operation?.status === 'queued' || operation?.status === 'running';

/**
 * An operation of the worker, followed until its end. One that was already over when the page was opened is only in
 * `last`.
 *
 * @param {boolean} enabled the state is for the admins only
 * @param {(api: MangaBundleAPI) => Promise<Object>} read
 * @param {(api: MangaBundleAPI) => Promise<Object>} begin
 * @param {string} key of the state in the answers
 * @returns {{shown: ?Object, last: ?Object, start: () => Promise<void>, dismiss: () => void}} `shown`: the one to show
 */
function useOperation(enabled, read, begin, key) {
    const api = useBackendApi();
    const [last, setLast] = React.useState(null);
    const [followed, setFollowed] = React.useState(null);

    const follow = React.useCallback(({ data }) => {
        const operation = data[key];
        setLast(operation);
        if (isActive(operation)) {
            setFollowed(operation.id);
        }
    }, [key]);
    const refresh = React.useCallback(() => read(api).then(follow, () => {}), [api, read, follow]);

    React.useEffect(() => {
        if (enabled) {
            refresh();
        }
    }, [enabled, refresh]);

    const active = isActive(last);
    React.useEffect(() => {
        if (!active) {
            return undefined;
        }
        const timer = setInterval(refresh, REFRESH);
        return () => clearInterval(timer);
    }, [active, refresh]);

    return {
        shown: last !== null && last.id === followed ? last : null,
        last,
        // The reason of a failure (the folder is not there) is in the message
        start: () => begin(api.withErrorHandling()).then(follow, () => {}),
        dismiss: () => setFollowed(null),
    };
}

const readScan = api => api.getScan();
const startScan = api => api.startScan();

/** The scan of the library shown */
export const useScan = enabled => useOperation(enabled, readScan, startScan, 'scan');

const readCheck = api => api.getReleaseCheck();
const startCheck = api => api.startReleaseCheck();

/** The check for new volumes */
export const useReleaseCheck = enabled => useOperation(enabled, readCheck, startCheck, 'check');
