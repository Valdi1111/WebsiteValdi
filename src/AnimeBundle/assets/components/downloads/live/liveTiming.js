/**
 * Timing helpers of the live downloads (DownloadsLiveProvider). Plain functions without React, so that a burst of
 * Mercure updates turns into few requests and few renders.
 */

/**
 * Throttle with a trailing call: the first call runs `fn` at once and opens a window of `wait` ms; the calls made
 * during the window are merged into ONE more run when it ends (which opens a new window). So `fn` runs at most once per
 * `wait`, and the last call of a burst is always followed by a run: what it announced is never missed.
 *
 * @param {() => void} fn
 * @param {number} wait ms
 * @returns {(() => void) & {cancel: () => void}} the throttled function; `cancel()` drops the window and a pending run
 */
export function createTrailingThrottle(fn, wait) {
    let timer = null;
    let pending = false;

    const fire = () => {
        fn();
        timer = setTimeout(windowEnd, wait);
    };
    const windowEnd = () => {
        timer = null;
        if (pending) {
            pending = false;
            fire();
        }
    };
    const call = () => {
        if (timer !== null) {
            pending = true;
            return;
        }
        fire();
    };
    call.cancel = () => {
        clearTimeout(timer);
        timer = null;
        pending = false;
    };

    return call;
}

/**
 * Debounce with a maximum wait: `fn` runs `wait` ms after the last call, but never later than `maxWait` ms after the
 * first call of the burst, so that updates arriving without pause still get through.
 *
 * @param {() => void} fn
 * @param {number} wait ms
 * @param {number} [maxWait] ms
 * @returns {(() => void) & {cancel: () => void}} the debounced function; `cancel()` drops a pending run
 */
export function createDebounce(fn, wait, maxWait = Infinity) {
    let timer = null;
    let firstAt = null;

    const run = () => {
        timer = null;
        firstAt = null;
        fn();
    };
    const call = () => {
        const now = Date.now();
        if (firstAt === null) {
            firstAt = now;
        }
        clearTimeout(timer);
        timer = setTimeout(run, Math.max(0, Math.min(wait, firstAt + maxWait - now)));
    };
    call.cancel = () => {
        clearTimeout(timer);
        timer = null;
        firstAt = null;
    };

    return call;
}
