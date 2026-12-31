import { endedSince, isActive, withActivity } from "@CoreBundle/components/activity/activities";
import { OPENED, useLive } from "@CoreBundle/components/live/LiveProvider";
import axios from "axios";
import React from "react";

/** @typedef {import("@CoreBundle/components/activity/activities").Activity} Activity */

/** How often the operations are asked for, while one waits or runs and no live updates come (ms) */
const REFRESH = 2000;
/** The same while they come: an update can be lost, and a worker that is killed sends none (ms) */
const REFRESH_LIVE = 15000;

/**
 * Null where there is no panel: for who is not an admin, and outside of an ActivityProvider
 *
 * @type {React.Context<?{site: string, activities: ?Activity[], refresh: () => void}>} `activities`: null until the
 *       first answer
 */
export const ActivityContext = React.createContext(null);
ActivityContext.displayName = 'ActivityContext';

const NOTHING = { activities: null, refresh: () => {} };

/** Its refresh() alone, which stays the same while the operations go on */
const RefreshContext = React.createContext(NOTHING.refresh);
RefreshContext.displayName = 'ActivityRefreshContext';

/**
 * The operations of the worker of a site, for the panel in the header (ActivityButton) and for the pages. It reads them
 * once, then follows them with the live updates: it goes inside a LiveProvider with operationsTopic(site), above
 * PageLayout.
 *
 * @param {'anime'|'books'|'manga'|'videos'} site
 * @param {boolean} enabled whether the user is an admin of the site: nobody else gets them
 * @param {React.ReactNode} children
 */
export default function ActivityProvider({ site, enabled, children }) {
    /** @type {[?Activity[], Function]} */
    const [activities, setActivities] = React.useState(null);
    // For each request that waits for its answer, what the live updates said since it was sent
    const [waiting] = React.useState(() => new Set());
    const sent = React.useRef(0);
    const answered = React.useRef(0);

    const refresh = React.useCallback(() => {
        const request = ++sent.current;
        const since = [];
        waiting.add(since);
        axios.get(`/api/activity/${site}`).then(({ data }) => {
            // Not after the answer to a later one
            if (request > answered.current) {
                answered.current = request;
                setActivities(since.reduce(withActivity, data.activities));
            }
        }, () => {}).finally(() => waiting.delete(since));
    }, [site, waiting]);

    React.useEffect(() => {
        if (enabled) {
            refresh();
        }
    }, [enabled, refresh]);

    const live = useLive(update => {
        if (enabled && update.type === OPENED) {
            refresh();
        } else if (enabled && update.type === 'activity') {
            waiting.forEach(since => since.push(update.activity));
            setActivities(known => withActivity(known ?? [], update.activity));
        }
    });

    const active = enabled && Boolean(activities?.some(isActive));
    React.useEffect(() => {
        if (!active) {
            return undefined;
        }
        const timer = setInterval(refresh, live ? REFRESH_LIVE : REFRESH);
        return () => clearInterval(timer);
    }, [active, live, refresh]);

    const value = React.useMemo(() => (enabled ? { site, activities, refresh } : null), [enabled, site, activities, refresh]);

    return (
        <ActivityContext value={value}>
            <RefreshContext value={enabled ? refresh : NOTHING.refresh}>{children}</RefreshContext>
        </ActivityContext>
    );
}

/**
 * @returns {{activities: ?Activity[], refresh: () => void}} refresh() asks for them again: after a request that starts
 *          one, for a page without live updates
 */
export function useActivities() {
    return React.useContext(ActivityContext) ?? NOTHING;
}

/**
 * The refresh() of useActivities(), for a component that must not render again at each step of an operation: the rows of
 * a long table
 *
 * @returns {() => void}
 */
export const useRefreshActivities = () => React.useContext(RefreshContext);

/**
 * The last run of an operation, null when there is none in the last day
 *
 * @param {string} key "manga.scan.9"
 * @returns {?Activity}
 */
export function useActivity(key) {
    return useActivities().activities?.find(activity => activity.key === key) ?? null;
}

/**
 * Calls `onChange` each time an operation goes on, also when somebody else or the night starts it: for a page that shows
 * what the operation changes. Not for a run that was already over when the page was opened.
 *
 * @param {string} key
 * @param {() => void} onChange it can change at every render
 * @param {boolean} [atEnd] only once it is over
 */
export function useActivityChange(key, onChange, atEnd = false) {
    const { activities } = useActivities();
    const activity = useActivity(key);
    const latest = React.useRef(onChange);
    latest.current = onChange;
    const known = activities !== null;
    const running = isActive(activity);
    const step = activity && `${activity.id} ${activity.status} ${activity.processed}`;
    // Undefined until the operations are known
    const last = React.useRef(undefined);

    React.useEffect(() => {
        if (!known || step === last.current) {
            return;
        }
        const isFirst = last.current === undefined;
        last.current = step;
        if (step !== null && (running ? !atEnd : !isFirst)) {
            latest.current();
        }
    }, [known, step, running, atEnd]);
}

/**
 * Calls `onEnd` with each operation that ends while the page is open, whoever started it: for a page that finds in
 * `pages` whether it is about what it shows.
 *
 * @param {(activity: Activity) => void} onEnd it can change at every render
 */
export function useActivityEnd(onEnd) {
    const { activities } = useActivities();
    const latest = React.useRef(onEnd);
    latest.current = onEnd;
    // Null until the operations are known
    const last = React.useRef(null);

    React.useEffect(() => {
        if (activities !== null && last.current !== null) {
            endedSince(last.current, activities).forEach(activity => latest.current(activity));
        }
        last.current = activities;
    }, [activities]);
}
