/** Pixels between two blocks, when they are large enough */
const WIDEST_GAP = 3;

/**
 * The space between the blocks of the progress bar: at most a fifth of a block, and none when they are too thin.
 *
 * @param {number} width of the bar (px)
 * @param {number} count of the blocks
 * @returns {number} whole pixels
 */
export function blockGap(width, count) {
    return Math.min(WIDEST_GAP, Math.floor(width / count / 5));
}

/**
 * The block under the pointer. The gap after a block belongs to it.
 *
 * @param {number} x pixels from the left side of the bar
 * @param {number} width of the bar
 * @param {number} count of the blocks
 * @param {boolean} rtl the first block is on the right
 * @returns {number} its index, in the order of the pages
 */
export function blockAt(x, width, count, rtl) {
    const fromLeft = Math.max(0, Math.min(Math.floor(x / width * count), count - 1));
    return rtl ? count - 1 - fromLeft : fromLeft;
}
