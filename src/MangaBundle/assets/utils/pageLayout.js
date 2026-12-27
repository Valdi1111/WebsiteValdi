/**
 * @typedef {{width: ?number, height: ?number}} PageSize pixels of an image, null when they are not known yet
 */

/** The shape of a page nothing is known of */
const COMMON_SIZE = { width: 2, height: 3 };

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
 * wider than tall (the scan of two pages).
 *
 * @param {{width: number, height: number}[]} sizes
 * @param {boolean} twoPages
 * @returns {number[][]} the numbers of the pages, from 1
 */
export function toSpreads(sizes, twoPages) {
    const alone = index => index === 0 || sizes[index].width > sizes[index].height;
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
 * The size on the screen of the pages of a spread: all as high, and as large as the window allows.
 *
 * @param {{width: number, height: number}[]} pages
 * @param {{width: number, height: number}} area
 * @param {boolean} fitWidth as wide as the window, also when they are higher than it
 * @returns {{width: number, height: number}[]}
 */
export function fitSpread(pages, area, fitWidth) {
    const ratio = pages.reduce((sum, page) => sum + page.width / page.height, 0);
    const height = fitWidth ? area.width / ratio : Math.min(area.height, area.width / ratio);
    return pages.map(page => ({ width: height * page.width / page.height, height }));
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
