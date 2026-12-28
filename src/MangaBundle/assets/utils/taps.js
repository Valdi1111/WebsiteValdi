/** How much of the pages, on each side, is not the middle */
const SIDE = 0.3;
/** Milliseconds between two taps that make a double tap */
const DOUBLE_TAP = 350;

/**
 * Where on the pages a tap is.
 *
 * @param {number} x from 0 (the left side of the window) to 1, as listenToTouches() tells it
 * @param {number} windowWidth
 * @param {{left: number, width: number}} area of the pages: next to a pinned panel they do not have the whole window
 * @returns {'left'|'middle'|'right'}
 */
export function tapSide(x, windowWidth, { left, width }) {
    const inside = (x * windowWidth - left) / width;
    return inside < SIDE ? 'left' : inside > 1 - SIDE ? 'right' : 'middle';
}

/**
 * Tells which taps are the second one of a double tap. The tap after it starts again: three quick taps are one double
 * tap.
 *
 * @returns {(now: number) => boolean} to call at each tap, with its time in milliseconds
 */
export function createDoubleTap() {
    let last = -Infinity;
    return now => {
        const second = now - last <= DOUBLE_TAP;
        last = second ? -Infinity : now;
        return second;
    };
}
