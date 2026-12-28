/**
 * Which page of the vertical mode is the one shown: the one under a line of the window. The line is in the middle, but
 * at the start of the part it is at the top, and goes down to the middle in the first half window of scrolling. With a
 * line that is always in the middle, the pages above it could never be shown when they are low.
 *
 * `height` is the one of the window, `most` how far the part can be scrolled.
 */

/** How far to scroll for the line to be in the middle */
const rampOf = (height, most) => Math.min(height / 2, most);

/**
 * @param {number} y pixels from the start of the part
 * @param {number[]} tops see toTops()
 * @returns {number} the page there, from 1
 */
export const pageAt = (y, tops) => Math.max(1, Math.min(tops.findLastIndex(top => top <= y) + 1, tops.length - 1));

/**
 * @param {number} scrollTop
 * @param {number[]} tops
 * @param {number} height
 * @param {number} most
 * @returns {number} the page shown, from 1
 */
export function shownPage(scrollTop, tops, height, most) {
    const down = scrollTop <= 0 ? 0 : Math.min(1, scrollTop / rampOf(height, most));
    return pageAt(scrollTop + down * height / 2, tops);
}

/**
 * Where to scroll for a page to be the one shown: to its top, or to its middle when it is so low that the line would be
 * under it.
 *
 * @param {number} page from 1
 * @param {number[]} tops
 * @param {number} height
 * @param {number} most
 * @returns {number} it can be more than `most`
 */
export function scrollToShow(page, tops, height, most) {
    const [top, bottom] = [tops[page - 1], tops[page]];
    if (page === 1 || bottom - top > height / 2) {
        return top;
    }
    const middle = (top + bottom) / 2;
    const ramp = rampOf(height, most);
    return middle > ramp + height / 2 ? middle - height / 2 : middle * ramp / (ramp + height / 2);
}
