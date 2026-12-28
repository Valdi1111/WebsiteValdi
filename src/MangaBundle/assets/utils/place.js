/**
 * @typedef {Object} Place
 * @property {number} page the page shown; one more than the last one is the end of the part
 * @property {{page: number, offset: number}} at what is saved: a page, and how much of it is above the window
 * @property {boolean} [atEnd] in the vertical mode, the end of the last page is on the screen
 */

/**
 * @typedef {Object} Reading
 * @property {Object} part PartDetail
 * @property {{width: ?number, height: ?number}[]} sizes of its pages, as they are known now
 * @property {Place} place
 * @property {boolean} checked false: the part comes from an answer asked ahead, and the server may know a newer place.
 *           Nothing is saved before it answers, or the last try fails
 * @property {number} opening grows when the part has to open again at another place
 */

/** @returns {Place} */
export const topOf = page => ({ page, at: { page, offset: 0 } });

/**
 * Where to open a part: at the place saved, or from the start when it was read to its end.
 *
 * @param {Object} part PartDetail
 * @returns {Place}
 */
export function startOf({ progress, page_count: count }) {
    if (!progress || (progress.finished && progress.page >= count)) {
        return topOf(1);
    }
    const page = Math.min(progress.page, count);
    return { page, at: { page, offset: progress.offset } };
}

/**
 * @param {Object} part PartDetail
 * @param {boolean} checked false for an answer asked ahead
 * @returns {Reading}
 */
export const toReading = (part, checked) => ({ part, sizes: part.pages, place: startOf(part), checked, opening: 0 });

/**
 * The server has answered again for a part opened from an answer asked ahead. The part goes to the place of the server
 * when it was saved meanwhile (another device, another tab), else it stays where the user has read to. It opens again
 * also when its pages are not the same any more.
 *
 * @param {Reading} reading
 * @param {Object} part PartDetail, the new answer
 * @returns {Reading}
 */
export function checkPart(reading, part) {
    const { version, progress } = reading.part;
    const isPlaceSame = JSON.stringify(part.progress) === JSON.stringify(progress);
    if (isPlaceSame && part.version === version) {
        return { ...reading, part, checked: true };
    }
    const opened = { ...toReading(part, true), opening: reading.opening + 1 };
    if (!isPlaceSame) {
        return opened;
    }
    const { at } = reading.place;
    return { ...opened, place: at.page <= part.page_count ? { page: at.page, at } : topOf(part.page_count) };
}

/**
 * The page typed by the user.
 *
 * @param {string} text
 * @param {number} count the pages of the part
 * @returns {?number} the nearest page there is, null when it is not a number
 */
export function typedPage(text, count) {
    return /^\s*\d+\s*$/.test(text) ? Math.max(1, Math.min(Number(text), count)) : null;
}
