import React from "react";

/**
 * A check for new volumes of the library, as the server tells it (ReleaseCheckProgress)
 *
 * @typedef {Object} ReleaseCheck
 * @property {string} id
 * @property {'queued'|'running'|'completed'|'failed'} status
 * @property {number} total shelves of the library
 * @property {number} processed
 * @property {{id: number, name: string}[]} unlinked shelves without a series
 * @property {{id: number, name: string}[]} errors shelves whose series could not be read
 * @property {?string} error why it failed
 */

/** Action of its Mercure updates, on the topic of "All books": {action, check} */
export const RELEASE_CHECK_ACTION = 'releases:progress';

/** The updates may be lost: while a check is active the index is read this often (ms) */
export const RELEASE_CHECK_REFRESH = 10000;

const STEPS = { queued: 0, running: 1, completed: 2, failed: 2 };

export const isActive = check => check?.status === 'queued' || check?.status === 'running';

/**
 * What to show after an answer or an update that may come late or in any order: never a step back of the same check,
 * nor one that was already over when the page was opened.
 *
 * @param {?ReleaseCheck} shown
 * @param {?ReleaseCheck} next null when the server knows none: a check that was active is lost
 * @returns {?ReleaseCheck}
 */
function latest(shown, next) {
    if (shown && next?.id === shown.id) {
        const ahead = (STEPS[next.status] - STEPS[shown.status]) || (next.processed - shown.processed);
        return ahead < 0 ? shown : next;
    }
    return isActive(next) ? next : (isActive(shown) ? null : shown);
}

/**
 * Follows the check for new volumes of the library: `follow` takes what the index, the button and the Mercure updates
 * say.
 *
 * @returns {{check: ?ReleaseCheck, follow: (check: ?ReleaseCheck) => void, dismiss: () => void}}
 */
export default function useReleaseCheck() {
    const [check, setCheck] = React.useState(null);
    const follow = React.useCallback(next => setCheck(shown => latest(shown, next)), []);
    const dismiss = React.useCallback(() => setCheck(null), []);
    return { check, follow, dismiss };
}
