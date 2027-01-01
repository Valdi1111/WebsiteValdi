import { DateTime } from "luxon";

const MINUTE = 60 * 1000;
const HOUR = 60 * MINUTE;
const DAY = 24 * HOUR;

/** From how long before its end an entry is ending soon: the days of the endgames on the dashboard */
const SOON = 3 * DAY;

/** What the chart shows before and, at most, after today */
const PAST_DAYS = 10;
const FUTURE_DAYS = 45;

/**
 * An event or a banner, as GET /api/timeline gives it.
 *
 * @typedef {{ id: number, kind: "event"|"banner", category: "character"|"weapon"|null, name: string, label: string|null, start_at: string, end_at: string, image_url: string|null, description: string|null, featured: { name: string, icon_url: string|null, preview_url: string|null }[] }} TimelineEntry
 */

/**
 * The entries of a game on a server, for one or more profiles ("hoyoverse:12").
 *
 * @typedef {{ key: string, profiles: string[], game: string, name: string, region: string|null, icon_url: string|null, entries: TimelineEntry[] }} GameTimeline
 */

export const KINDS = { event: "Events", banner: "Banners" };

/**
 * @param {number} ms
 * @returns {string} the two largest units: "2d 9h", "9h 36m", "36m"
 */
export function formatTimeLeft(ms) {
    const minutes = Math.max(0, Math.floor(ms / MINUTE));
    const [days, hours] = [Math.floor(minutes / 1440), Math.floor(minutes / 60) % 24];

    return days > 0 ? `${days}d ${hours}h` : hours > 0 ? `${hours}h ${minutes % 60}m` : `${minutes}m`;
}

/**
 * Where an entry is in its life, and what to say about it.
 *
 * @param {TimelineEntry} entry
 * @param {number} now
 * @returns {{ state: "upcoming"|"running"|"soon"|"ended", text: string }}
 */
export function stateOf({ start_at: startAt, end_at: endAt }, now) {
    const start = Date.parse(startAt);
    const left = Date.parse(endAt) - now;
    if (left <= 0) {
        return { state: "ended", text: "Ended" };
    }
    if (start > now) {
        return { state: "upcoming", text: `Starts in ${formatTimeLeft(start - now)}` };
    }

    return { state: left <= SOON ? "soon" : "running", text: `${formatTimeLeft(left)} left` };
}

/**
 * Name of the game, with the server when the user plays it on several.
 *
 * @param {GameTimeline} timeline
 * @param {GameTimeline[]} timelines
 * @returns {string}
 */
export function titleOf({ game, name, region }, timelines) {
    return timelines.filter((other) => other.game === game).length > 1 ? `${name} · ${region}` : name;
}

/**
 * The timeline to show: the one that the address names, by its key or by a profile, or the first one.
 *
 * @param {GameTimeline[]} timelines
 * @param {string} hash of the address ("#gi:+01:00:EU", "#hoyoverse:12")
 * @returns {GameTimeline|undefined}
 */
export function findTimeline(timelines, hash) {
    const name = decodeURIComponent(hash.slice(1));

    return timelines.find(({ key, profiles }) => key === name || profiles.includes(name)) ?? timelines[0];
}

/**
 * What is ending soon, for the dashboard: one element per game, kind and end, the nearest end first. The weapon banners
 * that end with a character banner are left out.
 *
 * @param {GameTimeline[]} timelines
 * @param {number} now
 * @returns {{ key: string, kind: string, timeline: GameTimeline, names: string[], end: number }[]}
 */
export function endingSoon(timelines, now) {
    const groups = new Map();
    timelines.forEach((timeline) => {
        const soon = timeline.entries.filter((entry) => stateOf(entry, now).state === "soon");
        const characterEnds = new Set(soon.filter(({ category }) => category === "character").map(({ end_at: end }) => end));
        soon.filter(({ category, end_at: end }) => category !== "weapon" || !characterEnds.has(end)).forEach(({ kind, name, end_at: endAt }) => {
            const key = `${timeline.key}|${kind}|${endAt}`;
            if (!groups.has(key)) {
                groups.set(key, { key, kind, timeline, names: [], end: Date.parse(endAt) });
            }
            groups.get(key).names.push(name);
        });
    });

    return [...groups.values()].sort((a, b) => a.end - b.end);
}

/**
 * @param {number} now
 * @returns {{ start: number, end: number }} what the chart can show, in whole days of the browser
 */
export function chartRange(now) {
    const today = DateTime.fromMillis(now).startOf("day");

    return { start: today.minus({ days: PAST_DAYS }).toMillis(), end: today.plus({ days: FUTURE_DAYS }).toMillis() };
}

/**
 * The days of the chart: from some days ago to the last end, in whole days of the browser.
 *
 * @param {TimelineEntry[]} entries
 * @param {number} now
 * @returns {{ start: number, end: number, ticks: { at: number, position: number, label: string }[] }} a tick per Monday
 */
export function buildAxis(entries, now) {
    const { start, end } = chartRange(now);
    const [first, limit] = [DateTime.fromMillis(start), DateTime.fromMillis(end)];
    const lastEnd = DateTime.fromMillis(Math.max(now, ...entries.map(({ end_at: endAt }) => Date.parse(endAt)))).endOf("day").plus(1);
    const last = lastEnd < limit ? lastEnd : limit;
    const axis = { start: first.toMillis(), end: last.toMillis(), ticks: [] };

    for (let monday = first.startOf("week").plus({ weeks: 1 }); monday < last; monday = monday.plus({ weeks: 1 })) {
        axis.ticks.push({ at: monday.toMillis(), position: positionOn(axis, monday.toMillis()), label: monday.setLocale("en").toFormat("d LLL") });
    }

    return axis;
}

/**
 * @param {{ start: number, end: number }} axis
 * @param {number} at
 * @returns {number} percentage of the width, within the chart
 */
export function positionOn({ start, end }, at) {
    return 100 * (Math.min(Math.max(at, start), end) - start) / (end - start);
}
