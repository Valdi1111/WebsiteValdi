import { DateTime } from "luxon";

/**
 * When a sequel starts: "5 ott 2026", or "ott 2027" and "2027" when the tracker does not know more
 *
 * @param {?string} date "2026-10-05", "2027-10" or "2027"
 */
export function startText(date) {
    if (date === null) {
        return "No date";
    }
    const [, month, day] = date.split("-");
    const known = month ? { year: "numeric", month: "short" } : { year: "numeric" };
    return DateTime.fromISO(date).setLocale("it").toLocaleString(day ? DateTime.DATE_MED : known);
}

/**
 * The order of the sequels: one without a date was only announced, so it comes after every date
 *
 * @param {{start_date: ?string}} a
 * @param {{start_date: ?string}} b
 */
export function byStart({ start_date: a }, { start_date: b }) {
    if (a === b) {
        return 0;
    }
    return a !== null && (b === null || a < b) ? -1 : 1;
}
