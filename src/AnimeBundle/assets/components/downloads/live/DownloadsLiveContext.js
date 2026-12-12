import { NO_PROGRESS } from "@AnimeBundle/components/downloads/live/downloadProgressStore";
import React from "react";

/**
 * Contexts and hooks of the live downloads (see DownloadsLiveProvider). A module of its own, without components: the
 * provider, the menu, the downloads table, the download detail and the failure notifier all import it.
 *
 * Two contexts, so that each consumer re-renders only for what it reads:
 * - DownloadsLiveContext: the state that changes now and then (running counter, changes, connection);
 * - DownloadsLiveStoreContext: a value that never changes (the progress store and the failure listeners), read by
 *   useDownloadProgress and useDownloadFailureListener, so the progress cells do not re-render on the counter.
 */

/**
 * @typedef {Object} DownloadsLiveState
 * @property {?number} running the downloads running right now (GET /downloads/live); null while unknown (not read
 *           yet, or every answer so far was "library busy" or an error)
 * @property {number} changesVersion bumped (debounced) after "changed" updates and each time the stream opens (the
 *           first time too, and after a reconnection): what shows downloads reloads when it changes; 0 until the first
 *           change
 * @property {?ReadonlySet<number>} lastChangedIds the downloads of the changes behind the last bump of changesVersion
 *           (the union of the updates merged into it); null when it also covers an opening of the stream, i.e.
 *           anything may have changed. A table reloads on every bump; a detail only when its id is in it, or when it
 *           is null
 * @property {boolean} connected whether the Mercure stream is open right now (false without a hub, while the user is
 *           loading, and while disconnected)
 */

/** @type {React.Context<?DownloadsLiveState>} */
export const DownloadsLiveContext = React.createContext(null);
DownloadsLiveContext.displayName = "DownloadsLiveContext";

/**
 * @typedef {Object} DownloadsLiveStore what never changes while the provider lives
 * @property {import("./downloadProgressStore").DownloadProgressStore} progressStore
 * @property {(listener: (failure: DownloadFailure) => void) => () => void} subscribeFailures listens to the
 *           downloads that gave up (admins only); returns the unsubscribe
 */

/**
 * A download that gave up, as the "failed" updates of the failures topic carry it (server: DownloadEventPublisher)
 *
 * @typedef {Object} DownloadFailure
 * @property {number} id the download
 * @property {?string} state its state now: error_starting, error_downloading or rejected_collision
 * @property {?string} episode the episode (after the season folder offset)
 * @property {?string} file its file name, null when it has none yet
 * @property {?string} title the title of its trigger anime in the cached list, null when unknown
 * @property {string} error the error of the last attempt (at most 300 characters)
 */

/** @type {React.Context<?DownloadsLiveStore>} */
export const DownloadsLiveStoreContext = React.createContext(null);
DownloadsLiveStoreContext.displayName = "DownloadsLiveStoreContext";

/**
 * The live state of the downloads: running counter, changes, connection.
 *
 * @returns {DownloadsLiveState}
 */
export function useDownloadsLive() {
    const ctx = React.useContext(DownloadsLiveContext);
    if (!ctx) {
        throw new Error("useDownloadsLive must be used inside <DownloadsLiveProvider>");
    }
    return ctx;
}

function useLiveStore(hookName) {
    const ctx = React.useContext(DownloadsLiveStoreContext);
    if (!ctx) {
        throw new Error(`${hookName} must be used inside <DownloadsLiveProvider>`);
    }
    return ctx;
}

/**
 * The latest yt-dlp progress of one download, read from the progress store: the component re-renders only when the
 * progress of THIS download changes (a new update, stale after 15 s without one, or dropped by a "changed" update).
 *
 * @param {number|string} id the download
 * @returns {import("./downloadProgressStore").DownloadProgressEntry} `{progress, stale, receivedAt}`; progress is null
 *          when none was received
 */
export function useDownloadProgress(id) {
    const { progressStore } = useLiveStore("useDownloadProgress");
    const subscribe = React.useCallback(listener => progressStore.subscribe(id, listener), [progressStore, id]);
    const getSnapshot = React.useCallback(() => progressStore.get(id), [progressStore, id]);
    const getServerSnapshot = React.useCallback(() => NO_PROGRESS, []);
    return React.useSyncExternalStore(subscribe, getSnapshot, getServerSnapshot);
}

/**
 * Calls `listener` with each download that gives up (the failures topic, admins only). The listener is read through a
 * ref: it may change at every render without subscribing again.
 *
 * @param {(failure: DownloadFailure) => void} listener
 */
export function useDownloadFailureListener(listener) {
    const { subscribeFailures } = useLiveStore("useDownloadFailureListener");
    const latest = React.useRef(listener);
    latest.current = listener;
    React.useEffect(() => subscribeFailures(failure => latest.current(failure)), [subscribeFailures]);
}
