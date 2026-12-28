/**
 * @typedef {{width: ?number, height: ?number}} PageSize pixels of an image, null when they are not known yet
 */

/** The size of a page nothing is known of */
const COMMON_SIZE = { width: 1200, height: 1800 };

/**
 * The size of every page. One that is not known yet is taken for another one of the same part.
 *
 * @param {PageSize[]} sizes
 * @returns {{width: number, height: number}[]}
 */
export function knownSizes(sizes) {
    const known = sizes.find(size => size.width && size.height) ?? COMMON_SIZE;
    return sizes.map(size => (size.width && size.height ? size : known));
}

/**
 * The pages shown together, in their order. With two pages side by side the cover stays alone, and so does a page
 * wider than tall (the scan of two pages). A volume with one more page at its start, or a chapter that starts on the
 * other side, has the wrong pages together: `shifted` puts the first page with the second one.
 *
 * @param {{width: number, height: number}[]} sizes
 * @param {boolean} twoPages
 * @param {boolean} [shifted]
 * @returns {number[][]} the numbers of the pages, from 1
 */
export function toSpreads(sizes, twoPages, shifted = false) {
    const alone = index => (index === 0 && !shifted) || sizes[index].width > sizes[index].height;
    const spreads = [];
    for (let index = 0; index < sizes.length; index++) {
        if (twoPages && !alone(index) && index + 1 < sizes.length && !alone(index + 1)) {
            spreads.push([index + 1, index + 2]);
            index++;
        } else {
            spreads.push([index + 1]);
        }
    }
    return spreads;
}

/**
 * What the pages are never larger than.
 *
 * @typedef {Object} ImageFit
 * @property {boolean} width the width of the window, for the two pages of a pair together
 * @property {boolean} height its height
 * @property {?number} maxWidth pixels of each page, null without a limit
 * @property {?number} maxHeight
 */

/**
 * The size on the screen of the pages of a spread: all as high, and as large as the image is, within the limits.
 *
 * @param {{width: number, height: number}[]} pages
 * @param {{width: number, height: number}} area
 * @param {ImageFit} fit
 * @returns {{width: number, height: number}[]}
 */
export function fitSpread(pages, area, fit) {
    const ratios = pages.map(page => page.width / page.height);
    const height = Math.min(
        Math.max(...pages.map(page => page.height)),
        fit.width ? area.width / ratios.reduce((sum, ratio) => sum + ratio, 0) : Infinity,
        fit.height ? area.height : Infinity,
        (fit.maxWidth ?? Infinity) / Math.max(...ratios),
        fit.maxHeight ?? Infinity,
    );
    return ratios.map(ratio => ({ width: height * ratio, height }));
}

/**
 * Where each page starts in the continuous scroll, one right under the other, in whole pixels.
 *
 * @param {{width: number, height: number}[]} sizes
 * @param {number} width of the column
 * @returns {number[]} one more than the pages: the last one is the end of the part
 */
export function toTops(sizes, width) {
    let bottom = 0;
    return [0, ...sizes.map(size => {
        bottom += width * size.height / size.width;
        return Math.round(bottom);
    })];
}
