import { FONT, FONT_SIZE, FONTS, GAP, LAYOUT, LAYOUTS, WIDTH } from "@BooksBundle/components/books/BookConstants";

/**
 * How the pages of a book are laid out: the only place that knows the mode, how many columns are really shown and how
 * wide the text is. computeLayout() turns the settings and the size of the reading area into a PageLayout, and
 * applyLayout() gives it to foliate's paginator, whose attributes have a meaning of their own.
 *
 * @typedef {object} PageLayout
 * @property {string} mode the setting: auto, single, double or scrolled
 * @property {boolean} scrolled the continuous scroll, else pages
 * @property {number} columns how many are shown, 1 or 2
 * @property {boolean} upright the area is taller than wide: foliate then never shows two columns
 * @property {number} textWidth pixels from the first letter to the last, both columns and the gap between them included
 * @property {number} gap pixels between two columns, and the least on the sides of the text
 * @property {?number} widestLine the limit in pixels of a single column, when it is what stops the text; else null
 * @property {number} margin pixels above and below the text
 * @property {number} pageHeight pixels a picture can take
 */

/** "Automatic" shows two columns when each has room for so many characters */
const COMFORTABLE_CHARACTERS = 45;
/** The settings never make a column narrower than this, if the window has the room */
const FEWEST_CHARACTERS = 30;
/** One column is never wider than this, in font sizes: longer lines are hard to follow back to their start */
const WIDEST_LINE = 52;
/** Between two columns, in font sizes: with less the lines of the two seem one */
const LEAST_GAP = 2;
const LEAST_SIDE_MARGIN = 8;
/** Above and below the text: a part of the height, so that a phone on its side keeps some lines */
const VERTICAL_MARGIN = { part: 0.07, least: 12, most: 48 };
/** foliate's own limit (max-block-size) */
const TALLEST_PAGE = 1440;

const SAMPLE = 'The quick brown fox jumps over the lazy dog, and then it sleeps until the evening comes.';
const characterWidths = new Map();

/** The average width of a character in the font of the reader, in pixels */
function characterWidth(settings) {
    const font = `${settings[FONT_SIZE]}px ${FONTS[settings[FONT]] ?? 'serif'}`;
    if (!characterWidths.has(font)) {
        const context = document.createElement('canvas').getContext('2d');
        context.font = font;
        characterWidths.set(font, context.measureText(SAMPLE).width / SAMPLE.length);
    }
    return characterWidths.get(font);
}

const between = (least, value, most) => Math.max(least, Math.min(value, most));

/**
 * @param {Object<string, *>} settings the reader settings
 * @param {{width: number, height: number}} area the space of the pages, in pixels
 * @param {number} [character] the average width of a character
 * @returns {PageLayout}
 */
export function computeLayout(settings, area, character = characterWidth(settings)) {
    const mode = Object.hasOwn(LAYOUTS, settings[LAYOUT]) ? settings[LAYOUT] : 'auto';
    const { flow, columns: wanted } = LAYOUTS[mode];
    const scrolled = flow === 'scrolled';
    const fontSize = settings[FONT_SIZE];
    const width = settings[WIDTH];
    const leastGap = LEAST_GAP * fontSize;
    const upright = area.height >= area.width;

    const roomForTwo = (Math.min(width, area.width - 2 * leastGap) - leastGap) / 2 >= COMFORTABLE_CHARACTERS * character;
    const columns = !upright && (wanted === 2 || (wanted === null && roomForTwo)) ? 2 : 1;

    // In "Automatic" the gap stops before the columns lose the room they were chosen for
    const leastColumn = (columns === 2 && wanted === null ? COMFORTABLE_CHARACTERS : FEWEST_CHARACTERS) * character;
    const wantedGap = Math.min(area.width, width) * settings[GAP] / 100;
    let wantedWidth;
    let gap;
    if (columns === 2) {
        wantedWidth = Math.max(width, 2 * leastColumn + leastGap);
        // The gap is also left on the two sides, so three of them have to fit in the area
        gap = Math.max(leastGap, Math.min(wantedGap, wantedWidth - 2 * leastColumn, (area.width - 2 * leastColumn) / 3));
    } else {
        wantedWidth = Math.max(leastColumn, Math.min(width, WIDEST_LINE * fontSize));
        gap = Math.max(LEAST_SIDE_MARGIN, Math.min(wantedGap, (area.width - leastColumn) / 2));
    }
    const room = area.width - 2 * gap;

    const margin = Math.round(between(VERTICAL_MARGIN.least, area.height * VERTICAL_MARGIN.part, VERTICAL_MARGIN.most));
    return {
        mode,
        scrolled,
        columns,
        upright,
        textWidth: Math.max(1, Math.min(wantedWidth, room)),
        gap,
        widestLine: columns === 1 && Math.min(width, room) > wantedWidth ? Math.round(wantedWidth) : null,
        margin,
        pageHeight: Math.max(1, Math.floor(Math.min(area.height - 2 * margin, scrolled ? Infinity : TALLEST_PAGE))),
    };
}

/**
 * Whether the lines of a book are vertical, as in the Japanese books whose pages go from right to left.
 *
 * @param {object} view the foliate-view, with its book open
 * @returns {boolean}
 */
export function hasVerticalText({ book, language }) {
    return book?.dir === 'rtl' && Boolean(language?.isCJK);
}

/**
 * The attributes of foliate's paginator that give a layout. Its container is `max-inline-size` × columns wide, and its
 * `gap` a percentage p from which it makes p / (1 - p) of the container: half of it goes on each side of a column.
 *
 * @param {PageLayout} layout
 * @param {{width: number, height: number, vertical?: boolean}} area vertical: see hasVerticalText()
 * @returns {Object<string, string>}
 */
export function paginatorAttributes({ scrolled, columns, textWidth, gap, margin }, { width, height, vertical = false }) {
    const container = scrolled ? width : textWidth + gap;
    const inlineSize = scrolled ? textWidth : container / columns;
    return {
        gap: `${100 * gap / (container + gap)}%`,
        margin: `${margin}px`,
        'max-column-count': String(columns),
        // Along the lines: with vertical ones it is the height of the page, which has no reason to be less than the area
        'max-inline-size': `${vertical ? Math.max(inlineSize, height) : inlineSize}px`,
        flow: scrolled ? 'scrolled' : 'paginated',
    };
}

/** These make the paginator lay the section out again as soon as they are set */
const LAID_OUT_AT_ONCE = ['max-inline-size', 'flow'];

/**
 * @param {HTMLElement} renderer foliate's paginator
 * @param {PageLayout} layout
 * @param {{width: number, height: number, vertical?: boolean}} area
 */
export function applyLayout(renderer, layout, area) {
    const changed = Object.entries(paginatorAttributes(layout, area))
        .filter(([name, value]) => renderer.getAttribute(name) !== value);
    changed.forEach(([name, value]) => renderer.setAttribute(name, value));
    if (changed.length > 0 && !changed.some(([name]) => LAID_OUT_AT_ONCE.includes(name))) {
        renderer.render();
    }
}

/**
 * The element foliate scrolls. It is in a closed shadow root, but the frame of the section shown is inside it.
 *
 * @param {object} view the foliate-view
 * @returns {?HTMLElement}
 */
export function scrollContainer(view) {
    return view.renderer?.getContents()[0]?.doc?.defaultView?.frameElement?.parentElement?.parentElement ?? null;
}

/**
 * In the continuous scroll, whether the end (or the start) of the file is on the screen.
 *
 * @param {object} view the foliate-view
 * @param {number} direction 1 for the end, -1 for the start
 * @returns {boolean}
 */
export function isAtEdge({ renderer }, direction) {
    return direction > 0 ? renderer.viewSize - renderer.end <= 2 : renderer.start <= 0;
}

/**
 * Whether the book has another file in the reading order after (or before) the one shown.
 *
 * @param {object} view the foliate-view
 * @param {number} direction
 * @returns {boolean}
 */
export function hasFile({ book, renderer }, direction) {
    const index = renderer.getContents()[0]?.index ?? 0;
    const others = direction > 0 ? book.sections.slice(index + 1) : book.sections.slice(0, index);
    return others.some(({ linear }) => linear !== 'no');
}
