/**
 * Sending the "Add books" requests (BookAddDrawer): a small promise pool and the message of a failed request
 */

// Requests running at once: each one parses an EPUB on the server (a Raspberry Pi) and publishes a Mercure update
export const ADD_CONCURRENCY = 3;

/**
 * @typedef {{status: "fulfilled", value: *}|{status: "rejected", reason: *}} SettledResult
 */

/**
 * Runs `task` on every item with at most `limit` tasks running at once, the items taken in order, and collects every
 * outcome like Promise.allSettled. Once `shouldContinue` returns false no task is started any more; the running ones
 * finish.
 *
 * @template T
 * @param {T[]} items
 * @param {number} limit the most tasks running at once
 * @param {(item: T, index: number) => Promise<*>} task
 * @param {Object} [options]
 * @param {() => boolean} [options.shouldContinue] asked before every new task
 * @param {(result: SettledResult, index: number) => void} [options.onSettled] called when each task ends
 * @returns {Promise<Array<?SettledResult>>} one result per item, in the order of the items; null for an item whose
 *          task never started
 */
export async function settlePool(items, limit, task, { shouldContinue = () => true, onSettled = () => {} } = {}) {
    const results = new Array(items.length).fill(null);
    let next = 0;

    async function worker() {
        while (next < items.length && shouldContinue()) {
            const index = next;
            next += 1;
            try {
                results[index] = { status: "fulfilled", value: await task(items[index], index) };
            } catch (reason) {
                results[index] = { status: "rejected", reason };
            }
            onSettled(results[index], index);
        }
    }

    const workers = Math.max(1, Math.min(limit, items.length));
    await Promise.all(Array.from({ length: workers }, worker));
    return results;
}

/**
 * Why a request failed, for the user: the backend's `detail`, else the HTTP status (its text, which HTTP/2 leaves
 * empty, or its code), else the error message (no answer at all)
 *
 * @param {*} err an axios error
 * @returns {string}
 */
export function errorDetail(err) {
    const response = err?.response;
    if (response) {
        const detail = response.data?.detail;
        if (typeof detail === "string" && detail.trim() !== "") {
            return detail;
        }
        if (response.statusText) {
            return `${response.status} ${response.statusText}`;
        }
        return `HTTP ${response.status}`;
    }
    return err?.message || "The request failed.";
}
