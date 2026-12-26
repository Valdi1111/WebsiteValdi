import { DateTime } from "luxon";

export function formatDateFromIso(text, defaultText = null) {
    if (!text) {
        return defaultText ?? text;
    }
    return DateTime.fromISO(text).setLocale('it').toLocaleString(DateTime.DATE_MED);
}

export function formatDateTimeFromIso(text, defaultText = null) {
    if (!text) {
        return defaultText ?? text;
    }
    return DateTime.fromISO(text).setLocale('it').toLocaleString(DateTime.DATETIME_MED);
}

export function formatDateFromTimestamp(seconds, defaultText = null) {
    if (!seconds) {
        return defaultText ?? seconds;
    }
    return DateTime.fromSeconds(seconds).setLocale('it').toLocaleString(DateTime.DATE_MED);
}

export function formatDateTimeFromTimestamp(seconds, defaultText = null) {
    if (!seconds) {
        return defaultText ?? seconds;
    }
    return DateTime.fromSeconds(seconds).setLocale('it').toLocaleString(DateTime.DATETIME_MED);
}

const locale = 'en-US';
const opts = {
    style: 'percent',
    minimumFractionDigits: 0,
    maximumFractionDigits: 0
};
const formatter = new Intl.NumberFormat(locale, opts);

export function formatPercentCalculate(amount, total) {
    return formatter.format((!amount || !total) ? 0 : (amount / total));
}

export function formatPercent(fraction) {
    return formatter.format(fraction || 0);
}

export function formatBytes(bytes) {
    if (bytes === undefined) {
        return null;
    }
    let i = 0;
    if (bytes) {
        i = Math.floor(Math.log(bytes) / Math.log(1024));
    }
    const sizes = ['B', 'KB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB'];
    return (bytes / Math.pow(1024, i)).toFixed(2) * 1 + ' ' + sizes[i];
}

/**
 * "850 ms", "1.2 s", "1 min 5 s"
 */
export function formatDuration(ms) {
    if (ms === null || ms === undefined) {
        return "-";
    }
    if (ms < 1000) {
        return `${ms} ms`;
    }
    if (ms < 60000) {
        return `${(ms / 1000).toFixed(1)} s`;
    }
    const seconds = Math.round(ms / 1000);
    return `${Math.floor(seconds / 60)} min ${seconds % 60} s`;
}

/**
 * "1 book", "1,234 books": a number with its noun, for the nouns whose plural only takes an "s"
 *
 * @param {number} count
 * @param {string} noun singular
 * @returns {string}
 */
export function formatCount(count, noun) {
    return `${count.toLocaleString()} ${noun}${count === 1 ? '' : 's'}`;
}
