/**
 * The Mercure authorization cookie of the site ("mercureAuthorization"), seen from the page.
 *
 * The hub lives on its own subdomain (MERCURE_HUB_URL), so one cookie is shared by every site (anime., books., games.,
 * videos.). The server always sets it whole, with every topic the user may receive from every bundle: when a page
 * loads, and on POST /api/mercure/refresh (CoreBundle ApiMercureController, the same path on every subdomain). The JWT
 * inside and the cookie expire LIFETIME (3600 s) after they are set; after that the hub refuses new connections.
 *
 * This module is shared by every subscription of the page (useMercureSubscription):
 * - refreshMercureAuthorization() asks the server for a new cookie; concurrent calls share one request.
 * - It remembers when the cookie was last renewed. The page load counts as a renewal (the page that loaded this module
 *   has just set the cookie).
 * - A keep-alive renews the cookie before it expires while at least one subscription holds it
 *   (acquireMercureKeepAlive): once more than KEEP_ALIVE_AFTER passed since the last renewal. It checks the elapsed
 *   time every minute and when the tab becomes visible again, instead of trusting one long timer: timers of a sleeping
 *   laptop or of a throttled background tab fire late, or not at all.
 */

/** Core route without host: the same URL on every subdomain */
export const MERCURE_REFRESH_URL = '/api/mercure/refresh';

/** Renew the cookie once it is older than this (it expires after 60 minutes) */
export const KEEP_ALIVE_AFTER = 50 * 60 * 1000;

/** How often the keep-alive looks at the age of the cookie */
const KEEP_ALIVE_CHECK_EVERY = 60 * 1000;

// When the server last answered for the cookie (see refreshMercureAuthorization): the page load counts as one
let lastRenewedAt = Date.now();
// The request running, shared by concurrent calls; null when none
let pending = null;
// Subscriptions holding the keep-alive, and its timer
let keepAliveHolders = 0;
let keepAliveTimer = null;

/**
 * @typedef {{status: "ok", count: number} | {status: "unauthorized"} | {status: "error"}} MercureRefreshResult
 * - `ok`: the cookie was renewed with `count` topic selectors; `0` means the user may receive nothing (the cookie was
 *   cleared): stop subscribing.
 * - `unauthorized`: 401, the session is gone: stop.
 * - `error`: anything else (503 "could not renew now", a redirect, another status, a network failure, an answer that
 *   is not the expected JSON): try again later.
 */

/**
 * Asks the server for a new cookie with every topic of the user. While a request runs, other calls get the same
 * promise, so the subscriptions of a page that all fail at once send one request. Never rejects.
 *
 * Redirects are not followed (`redirect: 'manual'`): a redirect to the login page would come back as an HTML 200 and
 * look like a success; here it is an opaque answer, so an `error`.
 *
 * An `ok` answer and an `unauthorized` one both restart the keep-alive's 50 minutes: after a 401 there is no cookie
 * to keep alive, and asking again every minute would only repeat the 401 (the subscriptions stop by themselves at
 * their next refused connection). An `error` leaves the time as it is, so the keep-alive tries again a minute later.
 *
 * @returns {Promise<MercureRefreshResult>}
 */
export function refreshMercureAuthorization() {
    if (pending) {
        return pending;
    }
    pending = fetch(MERCURE_REFRESH_URL, {
        method: 'POST',
        credentials: 'same-origin',
        redirect: 'manual',
        headers: { Accept: 'application/json' },
    })
        .then(response => {
            if (response.status === 401) {
                lastRenewedAt = Date.now();
                return { status: 'unauthorized' };
            }
            if (!response.ok) {
                return { status: 'error' };
            }
            return response.json().then(data => {
                if (typeof data?.count !== 'number') {
                    return { status: 'error' };
                }
                lastRenewedAt = Date.now();
                return { status: 'ok', count: data.count };
            });
        })
        .catch(() => ({ status: 'error' }))
        .finally(() => {
            pending = null;
        });

    return pending;
}

/**
 * Renews the cookie when it is older than KEEP_ALIVE_AFTER: called every minute and when the tab becomes visible
 */
function keepAliveCheck() {
    if (Date.now() - lastRenewedAt > KEEP_ALIVE_AFTER) {
        refreshMercureAuthorization();
    }
}

function onVisibilityChange() {
    if (document.visibilityState === 'visible') {
        keepAliveCheck();
    }
}

/**
 * Holds the keep-alive for one subscription: the first holder starts it (a check every minute, plus one each time the
 * tab becomes visible), the last release stops it.
 *
 * @returns {() => void} the release; calling it more than once releases only once
 */
export function acquireMercureKeepAlive() {
    keepAliveHolders++;
    if (keepAliveHolders === 1) {
        keepAliveTimer = setInterval(keepAliveCheck, KEEP_ALIVE_CHECK_EVERY);
        document.addEventListener('visibilitychange', onVisibilityChange);
        // The first subscription may come long after the page load: the cookie may already be old
        keepAliveCheck();
    }

    let released = false;
    return () => {
        if (released) {
            return;
        }
        released = true;
        keepAliveHolders--;
        if (keepAliveHolders === 0) {
            clearInterval(keepAliveTimer);
            keepAliveTimer = null;
            document.removeEventListener('visibilitychange', onVisibilityChange);
        }
    };
}
