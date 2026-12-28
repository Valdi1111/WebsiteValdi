/**
 * Where an arrow of a DashboardRow scrolls to: by as many cards as the row shows whole, with a card at its left edge.
 * No card is skipped, also when the row was left between two cards by hand.
 *
 * @param {{scrollLeft: number, clientWidth: number}} scroller the element that scrolls
 * @param {number} itemWidth
 * @param {number} gap
 * @param {1|-1} direction 1: towards the end
 * @returns {number} scrollLeft, which the browser keeps between the two ends
 */
export function scrollTarget({ scrollLeft, clientWidth }, itemWidth, gap, direction) {
    const step = itemWidth + gap;
    const shown = Math.max(1, Math.floor((clientWidth + gap) / step));
    // The browser may round scrollLeft: a card that is off by a pixel is at the edge
    const first = direction > 0 ? Math.floor((scrollLeft + 2) / step) : Math.ceil((scrollLeft - 2) / step);
    return Math.max(0, (first + direction * shown) * step);
}

/**
 * Whether a row is at its ends: both when all its cards fit.
 *
 * @param {{scrollLeft: number, clientWidth: number, scrollWidth: number}} scroller
 * @returns {{start: boolean, end: boolean}}
 */
export function rowEnds({ scrollLeft, clientWidth, scrollWidth }) {
    return { start: scrollLeft < 2, end: scrollLeft + clientWidth > scrollWidth - 2 };
}
