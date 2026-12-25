/**
 * Whether an error would come back for every other item too, so that going on is useless: no answer at all, a session
 * that expired (401), a role that is missing (403), or something the action needs that is not there now, such as an
 * unmounted disk (503)
 *
 * @param {*} err an axios error
 * @returns {boolean}
 */
export function stopsEveryItem(err) {
    return !err?.response || [401, 403, 503].includes(err.response.status);
}

/**
 * The outcome of a run of settlePool()
 *
 * @template T
 * @param {T[]} items
 * @param {Array<?import("@CoreBundle/api-utils").SettledResult>} results one per item, null when it was not started
 * @returns {{done: T[], failed: {item: T, reason: *}[], skipped: T[], left: T[]}} `left`: failed and skipped together,
 *          in the order of the items
 */
export function sortResults(items, results) {
    const outcome = { done: [], failed: [], skipped: [], left: [] };
    items.forEach((item, index) => {
        const result = results[index];
        if (result?.status === "fulfilled") {
            outcome.done.push(item);
            return;
        }
        outcome.left.push(item);
        if (result) {
            outcome.failed.push({ item, reason: result.reason });
        } else {
            outcome.skipped.push(item);
        }
    });
    return outcome;
}
