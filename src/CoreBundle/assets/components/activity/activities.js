import { formatBytes } from "../../format-utils.js";

/**
 * An operation of the worker, as the server tells it (ActivityLog)
 *
 * @typedef {Object} Activity
 * @property {string} id of the run
 * @property {string} key the same for every run of the operation: "manga.scan.9"
 * @property {string} title
 * @property {?{id: number, name: string}} library
 * @property {?string} link the page of the site it is about
 * @property {string[]} pages the ones of the site that show something else once it is over
 * @property {boolean} can_stop
 * @property {'queued'|'running'|'completed'|'failed'|'stopped'|'interrupted'} status
 * @property {number} processed
 * @property {?number} total null when nobody can know it
 * @property {boolean} in_bytes what the two numbers are
 * @property {number} errors_count
 * @property {?string} error why it failed
 * @property {?string} result what it did, once it is over
 * @property {boolean} has_details
 * @property {string} queued_at ISO 8601, as the next two
 * @property {?string} started_at
 * @property {?string} ended_at
 */

/** The ones that ended the server keeps (ActivityLog::MAX_ENDED) */
const MAX_ENDED = 10;

/**
 * The Mercure topic of the operations of a site, for its admins. An identifier for the hub only: it keeps the production
 * host on dev too. The server side is ActivitySite::topic(): keep both in step.
 *
 * @param {'anime'|'books'|'manga'|'videos'} site
 */
export const operationsTopic = site => `https://${site}.valdi.ovh/operations`;

/** @param {?Activity} activity */
export const isActive = activity => activity?.status === 'queued' || activity?.status === 'running';

/** One that was interrupted can go on: its worker was only slow */
const isOver = activity => ['completed', 'failed', 'stopped'].includes(activity.status);

/**
 * Whether it is over and there is something to look at: it did not come to its end, or it did with errors. Not one that
 * somebody stopped
 *
 * @param {Activity} activity
 */
export const hasTrouble = activity => activity.status === 'failed' || activity.status === 'interrupted'
    || (activity.status === 'completed' && activity.errors_count > 0);

/**
 * Whether a state is behind the one that is already known of the same run: the answers and the live updates can come in
 * any order.
 *
 * @param {Activity} next
 * @param {Activity} known
 */
const isBehind = (next, known) => next.processed < known.processed || (isOver(known) && !isOver(next));

/**
 * The list with one more state in it, as the server has it: the ones that wait or run, then the last run of each
 * operation that ended.
 *
 * @param {Activity[]} activities
 * @param {Activity} next
 * @returns {Activity[]} the same one when the state is an old one
 */
export function withActivity(activities, next) {
    const known = activities.find(({ id }) => id === next.id);
    if (known && isBehind(next, known)) {
        return activities;
    }
    // Another run of the same operation that seems to go on was interrupted: the next answer of the server says so. One
    // that ended stays until this one is over
    const others = activities.filter(activity => activity.id === next.id || activity.key !== next.key || (isActive(next) && !isActive(activity)));
    const all = known ? others.map(activity => (activity.id === next.id ? next : activity)) : [...others, next];
    return [
        ...all.filter(isActive),
        ...all.filter(activity => !isActive(activity)).sort((a, b) => Date.parse(b.ended_at) - Date.parse(a.ended_at)).slice(0, MAX_ENDED),
    ];
}

/**
 * The operations that ended between two states of the list
 *
 * @param {Activity[]} before
 * @param {Activity[]} now
 * @returns {Activity[]}
 */
export function endedSince(before, now) {
    return now.filter(({ id, status }) => !isActive({ status }) && !before.some(known => known.id === id && known.status === status));
}

/**
 * @param {Activity} activity
 * @returns {string} "34 / 120", or "3.2 GB / 20 GB"
 */
export function describeAmount({ processed, total, in_bytes: inBytes }) {
    const format = count => (inBytes ? formatBytes(count) : count.toLocaleString());
    return total ? `${format(processed)} / ${format(total)}` : format(processed);
}

/**
 * How far it is, for one that waits or runs: "34 / 120". One that waits for its next turn on the worker has done some.
 *
 * @param {Activity} activity
 * @returns {string}
 */
export function describeProgress(activity) {
    const { status, processed, total } = activity;
    if (processed > 0 || (total && status !== 'queued')) {
        return describeAmount(activity);
    }
    return status === 'queued' ? 'Waiting' : 'Running';
}
