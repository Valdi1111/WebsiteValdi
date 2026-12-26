import { errorDetail } from "@CoreBundle/api-utils";
import React from "react";

/** Time between two reads (ms) */
const REFRESH_INTERVAL = 10 * 1000;

/**
 * Data read when the component mounts and then every 10 seconds, not while the browser tab is hidden, and at once when
 * it becomes visible again. A failed read keeps the last data and shows no message: see RefreshFailedAlert.
 *
 * @template T
 * @param {() => Promise<import("axios").AxiosResponse<T>>} read the same function at every render
 * @returns {{ data: T|null, loadedAt: string|null, error: string|null, loading: boolean, reload: () => void }}
 *          `loadedAt`: when `data` arrived, ISO 8601. `error`: why the last read failed, null when it did not.
 *          `loading`: only for the first read and for `reload`, not for the periodic ones
 */
export default function usePeriodicData(read) {
    // `number`: the newest read answered so far. An answer older than it arrives too late and is dropped
    const [answer, setAnswer] = React.useState({ number: 0, data: null, loadedAt: null, error: null });
    // The read that the user waits for: the first one, then the one of the last reload
    const [awaited, setAwaited] = React.useState(1);
    const lastSent = React.useRef(0);

    const load = React.useCallback(() => {
        const number = ++lastSent.current;
        const apply = (change) => setAnswer(answer => number < answer.number ? answer : { ...answer, ...change, number });
        read().then(
            res => apply({ data: res.data, loadedAt: new Date().toISOString(), error: null }),
            err => apply({ error: errorDetail(err) })
        );

        return number;
    }, [read]);

    const reload = React.useCallback(() => setAwaited(load()), [load]);

    React.useEffect(() => {
        reload();
        const loadWhenVisible = () => {
            if (document.visibilityState === 'visible') {
                load();
            }
        };
        const timer = setInterval(loadWhenVisible, REFRESH_INTERVAL);
        document.addEventListener('visibilitychange', loadWhenVisible);

        return () => {
            clearInterval(timer);
            document.removeEventListener('visibilitychange', loadWhenVisible);
        };
    }, [load, reload]);

    return { data: answer.data, loadedAt: answer.loadedAt, error: answer.error, loading: answer.number < awaited, reload };
}
