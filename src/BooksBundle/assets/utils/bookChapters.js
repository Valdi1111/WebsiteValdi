/**
 * The chapters of a book as the contents have them: an entry goes from its place to the one of the next entry of the
 * same or of a higher level. A chapter can take several files (the pictures of a novel often are files of their own),
 * and a file can have several chapters.
 *
 * @typedef {{index: number, fragment: ?string}} Place a file of the book, and the id of an element in it if any
 */

/** As foliate's view.js, which counts the time by the bytes of the files */
const BYTES_PER_MINUTE = 1600;

/** The entries of the contents in reading order, each with its level */
const flatten = (items, level = 0) => (items ?? []).flatMap(item => [{ item, level }, ...flatten(item.subitems, level + 1)]);

/** @returns {?Place} null for an entry that leads nowhere: the title of a part can be only a title */
function placeOf(view, { href }) {
    const index = href ? view.resolveNavigation(href)?.index ?? -1 : -1;
    return index < 0 ? null : { index, fragment: view.book.splitTOCHref(href)[1] };
}

/**
 * @param {object} view the foliate-view, with its book open
 * @param {{id: number}} chapter the entry of the contents, or its id alone (foliate gives one to each)
 * @returns {?{start: Place, end: ?Place}} end: null for the last chapter
 */
function chapterPlaces(view, { id }) {
    const entries = flatten(view.book.toc);
    const at = entries.findIndex(({ item }) => item.id === id);
    const start = at < 0 ? null : placeOf(view, entries[at].item);
    if (!start) {
        return null;
    }
    let ended = false;
    for (const { item, level } of entries.slice(at + 1)) {
        ended ||= level <= entries[at].level;
        const place = ended ? placeOf(view, item) : null;
        if (place && place.index >= start.index) {
            return { start, end: place };
        }
    }
    return { start, end: null };
}

const elementAt = (view, doc, { fragment }) => (fragment ? view.book.getTOCFragment(doc, fragment) : null);

const isBefore = (node, element) => Boolean(element.compareDocumentPosition(node) & Node.DOCUMENT_POSITION_PRECEDING);

/**
 * The files of a chapter for foliate's search, each with the filter that leaves out the text of the other chapters.
 *
 * @param {object} view the foliate-view, with its book open
 * @param {?{id: number}} chapter null before the first entry of the contents: the file shown
 * @returns {{index: number, acceptNode: (node: Node) => number}[]}
 */
export function chapterFiles(view, chapter) {
    const shown = view.lastLocation.section.current;
    const { start, end } = (chapter && chapterPlaces(view, chapter)) ?? { start: { index: shown }, end: { index: shown + 1 } };
    const after = end === null ? view.book.sections.length : end.index + (end.fragment ? 1 : 0);
    const files = [];
    for (let index = start.index; index < after; index += 1) {
        // Looked for once, in the document the search has loaded
        let elements = null;
        files.push({
            index,
            acceptNode: node => {
                if (node.nodeType === Node.ELEMENT_NODE) {
                    return /^(script|style)$/i.test(node.localName) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_SKIP;
                }
                elements ??= {
                    first: index === start.index ? elementAt(view, node.ownerDocument, start) : null,
                    next: index === end?.index ? elementAt(view, node.ownerDocument, end) : null,
                };
                const { first, next } = elements;
                return (first && isBefore(node, first)) || (next && !isBefore(node, next))
                    ? NodeFilter.FILTER_REJECT
                    : NodeFilter.FILTER_ACCEPT;
            },
        });
    }
    return files;
}

/**
 * The minutes left in the chapter and in the book. foliate gives the ones of the file and of the book.
 *
 * @param {object} view the foliate-view, with its book open
 * @param {object} location its lastLocation
 * @returns {?{chapter: ?number, book: number}} chapter: null outside the contents. All null for a book with fixed
 *     pages, which most often are pictures
 */
export function timeLeft(view, { time, section, tocItem, range }) {
    if (!time || view.isFixedLayout) {
        return null;
    }
    const places = tocItem && chapterPlaces(view, tocItem);
    if (!places) {
        return { chapter: null, book: time.total };
    }
    const { sections } = view.book;
    const minutes = ({ linear, size }) => (linear !== 'no' && size > 0 ? size / BYTES_PER_MINUTE : 0);
    const end = places.end?.index ?? sections.length;
    let chapter = time.section;
    if (end === section.current && range) {
        const doc = range.startContainer.ownerDocument;
        const next = elementAt(view, doc, places.end);
        if (next) {
            // The rest of the file is of the next chapters, measured by its characters
            const before = doc.createRange();
            before.setStart(doc.body, 0);
            before.setEndBefore(next);
            chapter -= minutes(sections[end]) * (1 - before.toString().length / (doc.body.textContent.length || 1));
        }
    }
    sections.slice(section.current + 1, end).forEach(file => {
        chapter += minutes(file);
    });
    return { chapter: Math.max(0, chapter), book: time.total };
}
