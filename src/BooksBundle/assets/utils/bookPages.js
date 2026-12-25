import { SectionProgress } from "@foliate/progress.js";

/**
 * Jumps of the reader to a page number or to a fraction of the book.
 *
 * A "page" is a foliate location: 1500 bytes of the linear sections, whatever the font or the window. The page shown
 * in the footer is the one where the screen starts, so with large screens some numbers are never shown, and with small
 * ones several screens show the same number.
 *
 * foliate has view.goToFraction(), but its paginator turns a fraction of a section into a screen by counting from the
 * first to the last, while it reports where the screen shown starts: the two differ by up to a screen and a half,
 * enough to show another page than the one asked. Here the screen is chosen once the section is laid out, when the
 * number of its screens is known.
 */

/** As foliate's view.js creates its own SectionProgress, which it does not give out */
const BYTES_PER_PAGE = 1500;
const BYTES_PER_MINUTE = 1600;

/** Pixels past the target in the continuous scroll, where the browser rounds the scroll position */
const SCROLL_MARGIN = 2;

/** @typedef {{index: number, start: number, size: number}} Section a linear section, and the byte it starts at */

/**
 * @param {SectionProgress} progress
 * @returns {Section[]} the sections that count, in reading order
 */
function linearSections({ sizes }) {
    let start = 0;
    return sizes.map((size, index) => {
        const section = { index, start, size };
        start += size;
        return section;
    }).filter(section => section.size > 0);
}

/**
 * The screen of a section to show for a byte of the book: the one that contains it or, for a page number, the next
 * one when only that one is shown with that number.
 *
 * @param {SectionProgress} progress
 * @param {Section} section
 * @param {number} byte
 * @param {number} screens how many screens the section takes
 * @param {?number} page the page number wanted, null for a mere position
 * @returns {{screen: number, exact: boolean}} exact: the footer will show `page`
 */
export function screenFor(progress, section, byte, screens, page = null) {
    const containing = Math.max(0, Math.min(screens - 1, Math.floor((byte - section.start) / section.size * screens)));
    if (page === null) {
        return { screen: containing, exact: true };
    }
    const screen = [containing, containing + 1].find(candidate => candidate < screens
        && progress.getProgress(section.index, candidate / screens).location.current + 1 === page);
    return { screen: screen ?? containing, exact: screen !== undefined };
}

/**
 * @param {object} view the foliate-view, with its book open
 * @param {number} byte
 * @param {?number} page the page number wanted, null for a mere position
 */
async function goToByte(view, byte, page = null) {
    const { renderer } = view;
    const progress = new SectionProgress(view.book.sections, BYTES_PER_PAGE, BYTES_PER_MINUTE);
    const sections = linearSections(progress);
    const section = sections.findLast(({ start }) => start <= byte);
    if (!section) {
        return;
    }
    // The first section that starts inside the page wanted, if any: its first screen is shown with that number
    const starting = page === null ? undefined : sections.find(({ start }) => start >= byte && start < byte + BYTES_PER_PAGE);

    if (view.isFixedLayout) {
        // A section is a whole page of the book
        await renderer.goTo({ index: (starting ?? section).index });
        return;
    }

    let exact = true;
    await renderer.goTo({
        index: section.index,
        // Called once the section is laid out; the number it returns is a fraction of the section, as the renderer
        // understands it
        anchor: () => {
            if (renderer.scrolled) {
                return (byte - section.start) / section.size + SCROLL_MARGIN / renderer.viewSize;
            }
            // Without the empty screens the paginator adds before and after the section
            const screens = Math.max(1, renderer.pages - 2);
            const target = screenFor(progress, section, byte, screens, page);
            exact = target.exact;
            return screens > 1 ? target.screen / (screens - 1) : 0;
        },
    });
    if (!exact && starting) {
        await renderer.goTo({ index: starting.index, anchor: () => 0 });
    }
    // The renderer keeps the fraction, and would show other text after a new layout (font size, window, a phone turned
    // on its side): from here on it keeps to the text of the screen. In the continuous scroll the fraction does, and
    // the text would move by a few pixels. So it does on a screen with nothing on it (a tall empty block): foliate then
    // reports the body, whose start is the start of the section
    const { range } = view.lastLocation ?? {};
    if (range && !renderer.scrolled && range.startContainer !== range.startContainer.ownerDocument.body) {
        await renderer.scrollToAnchor(range);
    }
}

/**
 * Goes to a page, numbered from 1 as the footer shows it. When no screen starts inside that page, it shows the one that
 * contains the start of the page, whose number is lower.
 *
 * @param {object} view the foliate-view, with its book open
 * @param {number} page
 * @returns {Promise<void>}
 */
export function goToPage(view, page) {
    return goToByte(view, (page - 1) * BYTES_PER_PAGE, page);
}

/**
 * Goes to the screen that contains a fraction of the book.
 *
 * @param {object} view the foliate-view, with its book open
 * @param {number} fraction from 0 to 1
 * @returns {Promise<void>}
 */
export function goToFraction(view, fraction) {
    const { sizeTotal } = new SectionProgress(view.book.sections, BYTES_PER_PAGE, BYTES_PER_MINUTE);
    return goToByte(view, Math.max(0, Math.min(sizeTotal - 1, Math.floor(fraction * sizeTotal))));
}
