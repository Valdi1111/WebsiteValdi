/** How the progress bar shows: a line that grows under the pointer, a line with a light over the page, or nothing */
export const NORMAL = 'normal';
export const LIGHT = 'light';
export const HIDDEN = 'hidden';
/** Where it is */
export const BOTTOM = 'bottom';
export const LEFT = 'left';
export const RIGHT = 'right';

/** Pixels from its side of the pages where the pointer opens the bar. More than the bar has when it is open (Reader.css) */
const REACH = 72;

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
 * Whether the pointer is near enough to the bar to open it.
 *
 * @param {{clientX: number, clientY: number}} pointer
 * @param {{left: number, right: number, bottom: number}} area of the pages
 * @param {string} position
 * @returns {boolean}
 */
export function isNearBar({ clientX, clientY }, area, position) {
    const distances = { [LEFT]: clientX - area.left, [RIGHT]: area.right - clientX, [BOTTOM]: area.bottom - clientY };
    return distances[position] <= REACH;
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
