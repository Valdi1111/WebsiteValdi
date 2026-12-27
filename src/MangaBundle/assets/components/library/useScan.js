import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import React from "react";

/** How often the state of a scan is asked for, while it waits or runs (ms) */
const REFRESH = 2000;

/** @param {?Object} scan Scan */
export const isScanActive = scan => scan?.status === 'queued' || scan?.status === 'running';

/**
 * The scan of the manga folder, followed until its end. One that was already over when the page was opened is only in
 * `last`.
 *
 * @param {boolean} enabled the state is for the admins only
 * @returns {{scan: ?Object, last: ?Object, start: () => Promise<void>, dismiss: () => void}} `scan`: the one to show
 */
export default function useScan(enabled) {
    const api = useBackendApi();
    const [last, setLast] = React.useState(null);
    const [followed, setFollowed] = React.useState(null);

    const follow = React.useCallback(scan => {
        setLast(scan);
        if (isScanActive(scan)) {
            setFollowed(scan.id);
        }
    }, []);
    const refresh = React.useCallback(() => api.getScan().then(({ data }) => follow(data.scan), () => {}), [api, follow]);

    React.useEffect(() => {
        if (enabled) {
            refresh();
        }
    }, [enabled, refresh]);

    const active = isScanActive(last);
    React.useEffect(() => {
        if (!active) {
            return undefined;
        }
        const timer = setInterval(refresh, REFRESH);
        return () => clearInterval(timer);
    }, [active, refresh]);

    return {
        scan: last !== null && last.id === followed ? last : null,
        last,
        // The reason of a failure (the folder is not there) is in the message
        start: () => api.withErrorHandling().startScan().then(({ data }) => follow(data.scan), () => {}),
        dismiss: () => setFollowed(null),
    };
}
