/** The next part is asked for in the last pages: this many, or the last fifth of a short part */
const LAST_PAGES = 5;
/** The images of the next part to load */
const IMAGES = 3;
/** Milliseconds during which its answer can open it */
const KEPT = 5 * 60 * 1000;

/**
 * Whether it is time to load the next part.
 *
 * @param {number} page the last one on the screen, from 1
 * @param {number} count the pages of the part
 */
export const isNearEnd = (page, count) => page > count - Math.min(LAST_PAGES, Math.ceil(count / 5));

/**
 * The first pages the reader shows when it opens a part.
 *
 * @param {number} page the one it opens at (startOf)
 * @param {number} count the pages of the part
 * @returns {number[]}
 */
export const firstPages = (page, count) => Array.from({ length: IMAGES }, (_, key) => page + key).filter(number => number <= count);

/**
 * @param {number} askedAt milliseconds
 * @param {number} now
 */
export const isRecent = (askedAt, now) => now - askedAt < KEPT;
