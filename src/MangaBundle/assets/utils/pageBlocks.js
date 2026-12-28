/** How the progress bar shows: a line that grows under the pointer, a line with a light over the page, or nothing */
export const NORMAL = 'normal';
export const LIGHT = 'light';
export const HIDDEN = 'hidden';
/** Where it is */
export const BOTTOM = 'bottom';
export const LEFT = 'left';
export const RIGHT = 'right';

/** Pixels from its side of the pages where the pointer reaches the bar, before it is open */
const REACH = { [NORMAL]: 14, [LIGHT]: 14, [HIDDEN]: 72 };
/** Pixels of the bar the pointer is at, and of the lights (Reader.css) */
const OPEN_SIZE = { [NORMAL]: 44, [LIGHT]: 32, [HIDDEN]: 44 };

/** Pixels between two blocks, when they are large enough */
const WIDEST_GAP = 3;

/**
 * The space between the blocks of the progress bar: at most a fifth of a block, and none when they are too thin.
 *
 * @param {number} width of the bar, or the height of one on a side (px)
 * @param {number} count of the blocks
 * @returns {number} whole pixels
 */
export function blockGap(width, count) {
    return Math.min(WIDEST_GAP, Math.floor(width / count / 5));
}

/**
 * The block under the pointer. The gap after a block belongs to it.
 *
 * @param {number} x pixels from the left side of the bar, or from the top of one on a side
 * @param {number} width of the bar, or its height
 * @param {number} count of the blocks
 * @param {boolean} rtl the first block is on the right
 * @returns {number} its index, in the order of the pages
 */
export function blockAt(x, width, count, rtl) {
    const fromLeft = Math.max(0, Math.min(Math.floor(x / width * count), count - 1));
    return rtl ? count - 1 - fromLeft : fromLeft;
}

/**
 * Whether the pointer is at the bar. One that is open is larger, and stays open on the whole of it.
 *
 * @param {{clientX: number, clientY: number}} pointer
 * @param {{left: number, right: number, bottom: number}} area of the pages
 * @param {string} position
 * @param {string} style
 * @param {boolean} reached it was there already
 * @returns {boolean}
 */
export function isAtBar({ clientX, clientY }, area, position, style, reached) {
    const distances = { [LEFT]: clientX - area.left, [RIGHT]: area.right - clientX, [BOTTOM]: area.bottom - clientY };
    const reach = reached ? Math.max(OPEN_SIZE[style], REACH[style]) : REACH[style];
    return distances[position] <= reach;
}

/**
 * The light over a block: as long as the block, or as its numbers need. It stays within the bar.
 *
 * @param {number} index of the block
 * @param {number} width of the bar, or the height of one on a side (px)
 * @param {number} count of the blocks
 * @param {number} shortest pixels the numbers need
 * @returns {{start: number, length: number}} pixels, from the first block
 */
export function lightOver(index, width, count, shortest) {
    const length = Math.max(width / count, shortest);
    const start = (index + 0.5) * width / count - length / 2;
    return { start: Math.max(0, Math.min(start, width - length)), length };
}
