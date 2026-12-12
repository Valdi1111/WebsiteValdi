import { acquireMercureKeepAlive, refreshMercureAuthorization } from "@CoreBundle/components/mercure/mercureAuthorization";
import React from "react";

/**
 * Waits before recreating a connection the hub closed (refused), in ms, by failures in a row: the fifth and the next
 * ones wait 30 s
 */
export const RECONNECT_DELAYS = [1000, 2000, 5000, 10000, 30000];

// Topics are URLs: they cannot contain a line break
const SEPARATOR = '\n';

/**
 * One string for a set of topics, the same whatever their order and however often the array is rebuilt: empty and
 * duplicate topics are left out, `''` when none is left
 *
 * @param {?string|Array<?string>} topics
 * @returns {string}
 */
function topicsKey(topics) {
    const list = Array.isArray(topics) ? topics : [topics];
    return [...new Set(list.filter(topic => typeof topic === 'string' && topic !== ''))].sort().join(SEPARATOR);
}

/**
 * The hub URL of base.html.twig, null when the page has none. MERCURE_HUB_URL is a `const` of an inline script: a
 * global binding, not a property of `window`, hence the `typeof`.
 *
 * @returns {?string}
 */
function hubUrl() {
    return typeof MERCURE_HUB_URL === 'undefined' || !MERCURE_HUB_URL ? null : MERCURE_HUB_URL;
}

/**
 * Receives the private Mercure updates of one or more topics, and keeps receiving them across hub restarts, network
 * drops and cookie expiries.
 *
 * The hub reads the user's rights from the "mercureAuthorization" cookie, one for the whole site with every topic of
 * the user (see mercureAuthorization.js): the page load sets it, so a subscription needs nothing from the routes of
 * its page. A cookie that does not list a topic is not an error: the stream opens and that topic never arrives.
 *
 * - **Topics:** a string or an array; empty values are left out. The subscription depends on the set of topics, not
 *   on the array: a new array at every render, or another order, does not reconnect.
 * - **Nothing is opened** (and `connected` stays false) when `enabled` is false, when no topic is left, or when the
 *   page has no MERCURE_HUB_URL.
 * - **Messages:** each one is parsed as JSON and given to `onMessage`; data that is not JSON is ignored.
 *   `onMessage` and `onReconnect` are read through refs: they may change at every render without reconnecting.
 * - **Open:** `connected` becomes true and the wait before the next recreation starts again from 1 s. Every open
 *   except the first one of the subscription calls `onReconnect`: after a native reconnection, a recreation, or a
 *   first connection that needed retries. The consumer reloads what it shows there: a recreated stream has missed the
 *   updates published while it was down. A native reconnection sends Last-Event-ID and misses nothing, but reloading
 *   on every reconnection is the safe default.
 * - **Error, the browser retries** (`readyState` CONNECTING: a network drop, the hub closing the connection, which it
 *   does every few minutes and when the JWT expires): `connected` becomes false and the cookie is renewed in the
 *   background, once per disconnection (the browser fires an error at each failed retry, every few seconds while the
 *   hub is down), so that the retry already carries a valid cookie. The EventSource is NOT closed: it reconnects by
 *   itself and sends Last-Event-ID, so the hub replays what was missed.
 * - **Error, the hub refused** (`readyState` CLOSED: no cookie or an expired JWT gives a 401, and EventSource never
 *   retries after that): `connected` becomes false, the cookie is renewed, then a new EventSource is created after 1,
 *   2, 5, 10, then 30 s (and 30 s from then on) since the failures in a row. The subscription stops for good, until
 *   its topics or `enabled` change, when the renewal says the session is gone (`unauthorized`) or that the user may
 *   receive no topic at all (`count: 0`). A renewal that fails (`error`, e.g. 503) still recreates after the wait.
 * - **Keep-alive:** while the subscription is open or retrying it holds the shared keep-alive, which renews the cookie
 *   before it expires; it lets it go when it stops for good or unmounts.
 * - **Cleanup** (unmount, other topics, `enabled` false): closes the EventSource, clears the timer of a pending
 *   recreation, ignores a renewal still running, and sets `connected` back to false.
 *
 * Consumers that must not miss anything while `connected` is false (e.g. the progress of an operation) poll meanwhile.
 *
 * @param {?string|Array<?string>} topics
 * @param {(payload: *) => void} onMessage
 * @param {{enabled?: boolean, onReconnect?: () => void}} [options]
 * @returns {{connected: boolean}} whether the stream is open right now
 */
export default function useMercureSubscription(topics, onMessage, { enabled = true, onReconnect } = {}) {
    const key = topicsKey(topics);
    const messageHandler = React.useRef(onMessage);
    messageHandler.current = onMessage;
    const reconnectHandler = React.useRef(onReconnect);
    reconnectHandler.current = onReconnect;
    const [connected, setConnected] = React.useState(false);

    React.useEffect(() => {
        const hub = hubUrl();
        if (!enabled || !key || !hub) {
            return;
        }
        let url;
        try {
            url = new URL(hub, window.origin);
        } catch (e) {
            console.error('Invalid MERCURE_HUB_URL', e);
            return;
        }
        key.split(SEPARATOR).forEach(topic => url.searchParams.append('topic', topic));

        // Set by the cleanup: a renewal or a timer that ends later does nothing
        let disposed = false;
        // The current EventSource; null while waiting to recreate it, or once stopped
        let source = null;
        let retryTimer = null;
        // Connections refused in a row since the last open: picks the wait in RECONNECT_DELAYS
        let failures = 0;
        // Whether a connection of this subscription already opened or failed: the next open is a reconnection
        let reconnecting = false;
        const releaseKeepAlive = acquireMercureKeepAlive();

        // The hub refused: renew the cookie, then recreate after the wait, unless the renewal says to stop
        const recover = () => {
            const delay = RECONNECT_DELAYS[Math.min(failures, RECONNECT_DELAYS.length - 1)];
            failures++;
            refreshMercureAuthorization().then(result => {
                if (disposed) {
                    return;
                }
                if (result.status === 'unauthorized' || (result.status === 'ok' && result.count === 0)) {
                    releaseKeepAlive();
                    return;
                }
                retryTimer = setTimeout(() => {
                    retryTimer = null;
                    if (!disposed) {
                        connect();
                    }
                }, delay);
            });
        };

        const connect = () => {
            let current;
            try {
                current = new EventSource(url, { withCredentials: true });
            } catch (e) {
                console.error('Could not open the Mercure connection', e);
                releaseKeepAlive();
                return;
            }
            source = current;
            // Whether this disconnection already renewed the cookie (the browser retries every few seconds)
            let renewed = false;

            current.onopen = () => {
                if (disposed || source !== current) {
                    return;
                }
                renewed = false;
                failures = 0;
                setConnected(true);
                if (reconnecting) {
                    reconnectHandler.current?.();
                }
                reconnecting = true;
            };
            current.onmessage = event => {
                if (disposed || source !== current) {
                    return;
                }
                let payload;
                try {
                    payload = JSON.parse(event.data);
                } catch {
                    return;
                }
                messageHandler.current?.(payload);
            };
            current.onerror = () => {
                if (disposed || source !== current) {
                    return;
                }
                setConnected(false);
                reconnecting = true;
                if (current.readyState === EventSource.CLOSED) {
                    current.close();
                    source = null;
                    recover();
                } else if (!renewed) {
                    renewed = true;
                    refreshMercureAuthorization();
                }
            };
        };

        connect();

        return () => {
            disposed = true;
            clearTimeout(retryTimer);
            source?.close();
            source = null;
            releaseKeepAlive();
            setConnected(false);
        };
    }, [key, enabled]);

    return { connected };
}
