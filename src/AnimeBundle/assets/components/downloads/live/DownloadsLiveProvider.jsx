import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { isAnimeAdmin } from "@AnimeBundle/components/useIsAnimeAdmin";
import { createDownloadProgressStore } from "@AnimeBundle/components/downloads/live/downloadProgressStore";
import { DownloadsLiveContext, DownloadsLiveStoreContext } from "@AnimeBundle/components/downloads/live/DownloadsLiveContext";
import { createDebounce, createTrailingThrottle } from "@AnimeBundle/components/downloads/live/liveTiming";
import { DOWNLOAD_FAILURES_TOPIC, DOWNLOADS_TOPIC } from "@AnimeBundle/components/downloads/live/liveTopics";
import useMercureSubscription from "@CoreBundle/components/mercure/useMercureSubscription";
import { useCurrentUser } from "@CoreBundle/components/user/CurrentUserContext";
import React from "react";

/** The counter is read again at most once per this after "changed" updates, the last one always (ms) */
const RUNNING_THROTTLE = 500;
/** Reading of the counter while the stream is open: a killed worker frees its lock without any update (ms) */
const RUNNING_POLL_CONNECTED = 60 * 1000;
/** Reading of the counter while the stream is not open (no hub, dropped, refused) (ms) */
const RUNNING_POLL_DISCONNECTED = 10 * 1000;
/** changesVersion is bumped this long after the last "changed" update (or reconnection) of a burst (ms) */
const CHANGES_DEBOUNCE = 500;
/** ...but never later than this after the first one, so that updates without pause still get through (ms) */
const CHANGES_MAX_WAIT = 2000;

/** No download changed yet */
const NO_IDS = Object.freeze(new Set());

/**
 * The live downloads of the anime app: what the Mercure updates of the downloads tell the pages (see the bundle
 * README, "Live downloads"). Mounted once in App, above DetailDrawerProvider, so that the pages, the menu and the
 * details in the drawer all read it (DownloadsLiveContext: useDownloadsLive, useDownloadProgress,
 * useDownloadFailureListener).
 *
 * **Subscription.** One stream (the CoreBundle useMercureSubscription) on the downloads topic, plus the failures topic
 * for anime admins only. It opens once the user is known (the first answer of /api/me): opening before would open it
 * again with the failures topic as soon as an admin is loaded. Without a hub (no MERCURE_HUB_URL) nothing is opened
 * and only the polling below works.
 *
 * **Running counter** (`running`, the menu): GET /downloads/live, read
 * - when the provider mounts, and each time the stream opens (first open included: it closes the gap between the
 *   first read and the subscription, and a reconnection may have missed updates);
 * - after "changed" updates, throttled to one read per 500 ms with a trailing read, so the last update of a burst is
 *   always followed by a read;
 * - every 60 s while the stream is open (a killed worker frees its lock without any update), every 10 s while it is
 *   not; these periodic reads are skipped while the tab is hidden;
 * - when the tab becomes visible again.
 * An answer `null` (library busy) and a failed request keep the previous value, without any message; an answer older
 * than one already applied is dropped. `null` until the first number arrives.
 *
 * **Changes** (`changesVersion`, `lastChangedIds`): the "changed" updates (`{type: "changed", ids}`) and the
 * openings of the stream (reconnections, and the first opening too: the pages loaded their rows before the stream
 * opened, and an update published in between would be lost) are merged for 500 ms after the last one (2 s at most
 * after the first one), then changesVersion is bumped once, with lastChangedIds the union of their ids, or null when
 * an opening is among them (anything may have changed while the stream was not open). The downloads table reloads
 * silently on every bump; a download detail reloads when its id is in it, or when it is null. So a page load costs
 * one extra silent reload of the table, half a second after the stream opens.
 *
 * **Progress** (`{type: "progress", id, ...}`): kept in a store outside React state (downloadProgressStore), never in
 * this provider's state: it arrives up to once per second per download, and only the components showing that
 * download re-render (useDownloadProgress). A "changed" update drops the progress of its downloads at once (their
 * state may be over; a running one sends a new progress within a second). A progress without update for 15 s is
 * stale.
 *
 * **Failures** (`{type: "failed", ...}`, admins only): given to the listeners of useDownloadFailureListener, i.e. the
 * DownloadFailureNotifier mounted inside DetailDrawerProvider (it needs openDetail, which this provider cannot read
 * from above it). Ignored for a user who is not an anime admin.
 *
 * @param {React.ReactNode} children
 */
export default function DownloadsLiveProvider({ children }) {
    const api = useBackendApi();
    const { user, loading } = useCurrentUser();
    const isAdmin = isAnimeAdmin(user);
    // The first answer of /api/me came (a later reload keeps the user, and loading is true again only with a user)
    const userKnown = Boolean(user) || !loading;

    const [running, setRunning] = React.useState(null);
    const [changes, setChanges] = React.useState({ version: 0, ids: NO_IDS });

    const [progressStore] = React.useState(() => createDownloadProgressStore());
    const failureListeners = React.useRef(new Set());
    const subscribeFailures = React.useCallback(listener => {
        failureListeners.current.add(listener);
        return () => {
            failureListeners.current.delete(listener);
        };
    }, []);
    const store = React.useMemo(() => ({ progressStore, subscribeFailures }), [progressStore, subscribeFailures]);

    // False once unmounted: late answers do nothing
    const mounted = React.useRef(false);
    // Reads of the counter: the number of the last one sent, and of the newest one whose number was applied
    const runningReads = React.useRef({ sent: 0, applied: 0 });

    const readRunning = React.useCallback(() => {
        const seq = ++runningReads.current.sent;
        api.downloads()
            .live()
            .then(res => {
                const value = res?.data?.running;
                // null = library busy: keep the previous value. An answer older than an applied one is dropped
                if (!mounted.current || typeof value !== "number" || seq < runningReads.current.applied) {
                    return;
                }
                runningReads.current.applied = seq;
                // A count that moved without an event (an update lost while the hub was down): anything may have changed
                if (lastRunning.current !== null && lastRunning.current !== value) {
                    pendingChanges.current.all = true;
                    timingRef.current?.bumpChanges();
                }
                lastRunning.current = value;
                setRunning(value);
            }, () => {
                // Keep the previous value: the next read tries again
            });
    }, [api]);
    // The last count applied, and the timing helpers (built below), for readRunning
    const lastRunning = React.useRef(null);
    const timingRef = React.useRef(null);
    const readRunningRef = React.useRef(readRunning);
    readRunningRef.current = readRunning;

    // Merged changes waiting for the debounce: their ids, and whether a reconnection is among them
    const pendingChanges = React.useRef({ ids: new Set(), all: false });

    // Built once: they call the latest functions through refs
    const [timing] = React.useState(() => ({
        readRunningThrottled: createTrailingThrottle(() => readRunningRef.current(), RUNNING_THROTTLE),
        bumpChanges: createDebounce(() => {
            const { ids, all } = pendingChanges.current;
            pendingChanges.current = { ids: new Set(), all: false };
            if (mounted.current) {
                setChanges(previous => ({ version: previous.version + 1, ids: all ? null : ids }));
            }
        }, CHANGES_DEBOUNCE, CHANGES_MAX_WAIT),
    }));
    timingRef.current = timing;

    React.useEffect(() => {
        mounted.current = true;
        return () => {
            mounted.current = false;
            timing.readRunningThrottled.cancel();
            timing.bumpChanges.cancel();
            progressStore.dispose();
        };
    }, [timing, progressStore]);

    // Read through a ref by the subscription: it may change at every render
    const onMessage = payload => {
        switch (payload?.type) {
            case "changed": {
                const ids = Array.isArray(payload.ids) ? payload.ids.map(Number).filter(Number.isFinite) : [];
                if (ids.length === 0) {
                    return;
                }
                progressStore.delete(ids);
                ids.forEach(id => pendingChanges.current.ids.add(id));
                timing.bumpChanges();
                timing.readRunningThrottled();
                return;
            }
            case "progress":
                if (payload.id !== undefined && payload.id !== null) {
                    progressStore.set(payload.id, payload);
                }
                return;
            case "failed":
                if (isAdmin && payload.id !== undefined && payload.id !== null) {
                    failureListeners.current.forEach(listener => listener(payload));
                }
                return;
            default:
                return;
        }
    };

    // The stream opened again after a drop or a refusal: updates may have been missed (the "connected" effect below
    // does the same and reads the counter; both merge in the debounce)
    const onReconnect = () => {
        pendingChanges.current.all = true;
        timing.bumpChanges();
    };

    const topics = isAdmin ? [DOWNLOADS_TOPIC, DOWNLOAD_FAILURES_TOPIC] : [DOWNLOADS_TOPIC];
    const { connected } = useMercureSubscription(topics, onMessage, { enabled: userKnown, onReconnect });

    // First read when the app mounts
    React.useEffect(() => {
        readRunning();
    }, [readRunning]);

    // Each time the stream opens, the first time too: the pages loaded their rows before it opened (it waits for
    // /api/me), and a reconnection may have missed updates. The changes are merged with the ones of onReconnect
    React.useEffect(() => {
        if (connected) {
            readRunning();
            pendingChanges.current.all = true;
            timing.bumpChanges();
        }
    }, [connected, readRunning, timing]);

    // Periodic reads: rarely while the stream is open, often while it is not; not while the tab is hidden
    React.useEffect(() => {
        const timer = setInterval(() => {
            if (document.visibilityState !== "hidden") {
                readRunning();
            }
        }, connected ? RUNNING_POLL_CONNECTED : RUNNING_POLL_DISCONNECTED);
        return () => clearInterval(timer);
    }, [connected, readRunning]);

    // The tab becomes visible again: timers of a hidden tab are throttled, and the periodic reads were skipped
    React.useEffect(() => {
        const onVisibilityChange = () => {
            if (document.visibilityState === "visible") {
                readRunning();
            }
        };
        document.addEventListener("visibilitychange", onVisibilityChange);
        return () => document.removeEventListener("visibilitychange", onVisibilityChange);
    }, [readRunning]);

    const value = React.useMemo(() => ({
        running,
        changesVersion: changes.version,
        lastChangedIds: changes.ids,
        connected,
    }), [running, changes, connected]);

    return (
        <DownloadsLiveStoreContext value={store}>
            <DownloadsLiveContext value={value}>
                {children}
            </DownloadsLiveContext>
        </DownloadsLiveStoreContext>
    );
}
