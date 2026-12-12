/**
 * The latest yt-dlp progress of each running download, kept OUTSIDE React state: the worker publishes it up to once
 * per second per download, and holding it in a context would re-render the menu, the table and every row each time.
 * Components read one download each through useDownloadProgress(id) (useSyncExternalStore), so a progress update
 * re-renders only the cells and details that show that download.
 *
 * Plain module without React; DownloadsLiveProvider creates one store and feeds it from the Mercure updates.
 */

/** A progress that got no update for this long is reported as stale (ms) */
export const PROGRESS_STALE_AFTER = 15000;

/**
 * The yt-dlp progress of a running download, as the "progress" updates carry it (server: Model/DownloadProgress).
 * Sizes and speeds are kept as yt-dlp prints them ("350.00MiB", "2.00MiB/s"): they are only shown.
 *
 * @typedef {Object} DownloadProgress
 * @property {?number} percent 0-100; null when nothing is known yet
 * @property {?string} total the total size, null when unknown
 * @property {boolean} estimated the total is an estimate (fragmented downloads: shown with "~")
 * @property {?string} downloaded the size downloaded so far, when yt-dlp prints it instead of a percentage
 * @property {?string} speed
 * @property {?string} eta time left, "01:23" or "1:02:03"
 * @property {?number} fragment the fragment being downloaded, for fragmented downloads
 * @property {?number} fragments the fragment count
 * @property {boolean} finished the final line of yt-dlp (100%): only the post-processing and the result are left
 */

/**
 * What the store knows about one download. The same object is returned until it changes (useSyncExternalStore
 * compares snapshots by identity).
 *
 * @typedef {Object} DownloadProgressEntry
 * @property {?DownloadProgress} progress the latest progress; null when none was received (or it was dropped)
 * @property {boolean} stale no update for PROGRESS_STALE_AFTER: the worker may be busy, stopped, or the updates lost
 * @property {?number} receivedAt when the progress arrived (ms since the epoch)
 */

/** The entry of a download without progress: one shared object, so the snapshot stays the same */
export const NO_PROGRESS = Object.freeze({ progress: null, stale: false, receivedAt: null });

/**
 * @typedef {Object} DownloadProgressStore
 * @property {(id: number|string) => DownloadProgressEntry} get the entry of a download (NO_PROGRESS when none)
 * @property {(id: number|string, progress: DownloadProgress) => void} set stores a new progress (not stale), and
 *           marks it stale after PROGRESS_STALE_AFTER without another one; a final progress (`finished`) never goes
 *           stale: after it only the post-processing is left, which prints nothing
 * @property {(ids: Array<number|string>) => void} delete forgets the progress of these downloads (a "changed"
 *           update: their state may be over)
 * @property {(id: number|string, listener: () => void) => () => void} subscribe listens to the changes of ONE
 *           download; returns the unsubscribe
 * @property {() => void} dispose clears the stale timers (the provider unmounts)
 */

/**
 * A new, empty store. Ids are compared as numbers (rows and the Mercure updates use numbers, a detail may get a
 * string); a value that is not a number is ignored.
 *
 * @param {number} [staleAfter] ms
 * @returns {DownloadProgressStore}
 */
export function createDownloadProgressStore(staleAfter = PROGRESS_STALE_AFTER) {
    /** @type {Map<number, DownloadProgressEntry>} */
    const entries = new Map();
    /** @type {Map<number, Set<() => void>>} */
    const listeners = new Map();
    /** @type {Map<number, ReturnType<typeof setTimeout>>} */
    const staleTimers = new Map();

    const toKey = id => {
        const key = Number(id);
        return Number.isFinite(key) ? key : null;
    };
    const notify = key => {
        listeners.get(key)?.forEach(listener => listener());
    };
    const clearStaleTimer = key => {
        if (staleTimers.has(key)) {
            clearTimeout(staleTimers.get(key));
            staleTimers.delete(key);
        }
    };

    return {
        get(id) {
            const key = toKey(id);
            return (key !== null && entries.get(key)) || NO_PROGRESS;
        },

        set(id, progress) {
            const key = toKey(id);
            if (key === null || !progress) {
                return;
            }
            clearStaleTimer(key);
            entries.set(key, Object.freeze({ progress, stale: false, receivedAt: Date.now() }));
            if (!progress.finished) {
                staleTimers.set(key, setTimeout(() => {
                    staleTimers.delete(key);
                    const entry = entries.get(key);
                    if (entry && !entry.stale) {
                        entries.set(key, Object.freeze({ ...entry, stale: true }));
                        notify(key);
                    }
                }, staleAfter));
            }
            notify(key);
        },

        delete(ids) {
            for (const id of ids) {
                const key = toKey(id);
                if (key === null) {
                    continue;
                }
                clearStaleTimer(key);
                if (entries.delete(key)) {
                    notify(key);
                }
            }
        },

        subscribe(id, listener) {
            const key = toKey(id);
            if (key === null) {
                return () => {};
            }
            if (!listeners.has(key)) {
                listeners.set(key, new Set());
            }
            listeners.get(key).add(listener);
            return () => {
                const set = listeners.get(key);
                if (set) {
                    set.delete(listener);
                    if (set.size === 0) {
                        listeners.delete(key);
                    }
                }
            };
        },

        dispose() {
            staleTimers.forEach(timer => clearTimeout(timer));
            staleTimers.clear();
        },
    };
}
