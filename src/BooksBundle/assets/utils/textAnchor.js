/**
 * Text anchors of bookmarks, notes and the reading position.
 *
 * A CFI is a path of element indexes: when the book is edited before that point, or its sections are reordered, the
 * same CFI points to other text, and foliate never reports it (a CFI whose nodes are gone lands on the nearest one).
 * So bookmarks, notes and the reading position also keep a quote of the text they are attached to, as a W3C Web
 * Annotation TextQuoteSelector ("text" is the exact text, "prefix" and "suffix" the text right around it), and the
 * href of their section. When the book opens, checkAnnotations() and locatePosition() verify each CFI against its
 * quote and find the text again when it moved.
 *
 * - A note anchors its highlighted range: its exact text is the whole highlight.
 * - A bookmark and the reading position anchor a point: the exact text is the text that follows the point.
 *
 * Text is compared without any whitespace and in Unicode NFC: line breaks, indentation, non-breaking spaces and the
 * separators a selection puts between paragraphs do not matter, so reformatting the XHTML keeps the anchors valid.
 * A change to the words themselves does: such an anchor is reported as lost.
 */

/** Characters kept on each side of the anchored text */
export const CONTEXT_LENGTH = 32;
/** Characters of text kept after an anchored point */
export const POINT_TEXT_LENGTH = 64;
/** Characters (without whitespace) of a point's text that must still follow it to call it in place */
const POINT_MATCH_LENGTH = 24;

/** The form text is compared in */
const strip = text => (text ?? '').normalize('NFC').replace(/\s+/g, '');

const bodyOf = doc => doc.body ?? doc.documentElement;

function textBefore(doc, container, offset) {
    const range = doc.createRange();
    range.setStart(bodyOf(doc), 0);
    range.setEnd(container, offset);
    return range.toString();
}

function textAfter(doc, container, offset) {
    const body = bodyOf(doc);
    const range = doc.createRange();
    range.setStart(container, offset);
    range.setEnd(body, body.childNodes.length);
    return range.toString();
}

/**
 * Anchor of a highlighted range (a note).
 * @param {Document} doc
 * @param {Range} range
 * @returns {{text: string, prefix: string, suffix: string}}
 */
export function quoteRange(doc, range) {
    return {
        text: range.toString(),
        prefix: textBefore(doc, range.startContainer, range.startOffset).slice(-CONTEXT_LENGTH),
        suffix: textAfter(doc, range.endContainer, range.endOffset).slice(0, CONTEXT_LENGTH),
    };
}

/**
 * Anchor of a point (a bookmark, the reading position): the text that follows it, and the text before it. Leading
 * whitespace is skipped, so the text starts with what the reader sees.
 * @param {Document} doc
 * @param {Range} range only its start counts
 * @returns {{text: string, prefix: string, suffix: null}}
 */
export function quotePoint(doc, range) {
    return {
        text: textAfter(doc, range.startContainer, range.startOffset).trimStart().slice(0, POINT_TEXT_LENGTH),
        prefix: textBefore(doc, range.startContainer, range.startOffset).slice(-CONTEXT_LENGTH),
        suffix: null,
    };
}

/**
 * Whether a range still holds the anchored text: the whole highlight for a note, the start of the following text for
 * a point.
 * @param {Document} doc
 * @param {Range} range
 * @param {{text: ?string}} anchor
 * @param {'note'|'bookmark'|'position'} kind
 */
export function rangeMatches(doc, range, anchor, kind) {
    const expected = strip(anchor.text);
    if (!expected) {
        return false;
    }
    if (kind === 'note') {
        return strip(range.toString()) === expected;
    }
    const following = strip(textAfter(doc, range.startContainer, range.startOffset).slice(0, POINT_TEXT_LENGTH * 4));
    return following.startsWith(expected.slice(0, POINT_MATCH_LENGTH));
}

/**
 * The text of a document without whitespace, with the way back to its text nodes.
 */
function indexText(doc) {
    const walker = doc.createTreeWalker(bodyOf(doc), NodeFilter.SHOW_TEXT);
    const nodes = [];
    let raw = '';
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
        // NFC per node, so that positions stay within each node
        const data = node.data.normalize('NFC');
        nodes.push({ node, start: raw.length, length: data.length });
        raw += data;
    }
    let text = '';
    const toRaw = [];
    for (let i = 0; i < raw.length; i++) {
        if (!/\s/.test(raw[i])) {
            text += raw[i];
            toRaw.push(i);
        }
    }
    return { nodes, raw, text, toRaw };
}

/** Text node and offset of a position in the raw text */
function pointAt(index, rawPosition) {
    let low = 0;
    let high = index.nodes.length - 1;
    while (low < high) {
        const middle = (low + high + 1) >> 1;
        if (index.nodes[middle].start <= rawPosition) {
            low = middle;
        } else {
            high = middle - 1;
        }
    }
    const { node, start } = index.nodes[low];
    return { node, offset: Math.max(0, Math.min(rawPosition - start, node.data.length)) };
}

/** Position in the stripped text of a DOM point, to compare candidates with where the old CFI landed */
function strippedPositionOf(index, container, offset) {
    let entry = index.nodes.find(candidate => candidate.node === container);
    let rawPosition;
    if (entry) {
        rawPosition = entry.start + Math.min(offset, entry.length);
    } else {
        // An element: the first text node inside or after it
        entry = index.nodes.find(candidate => {
            const position = container.compareDocumentPosition(candidate.node);
            return (position & Node.DOCUMENT_POSITION_FOLLOWING) || (position & Node.DOCUMENT_POSITION_CONTAINED_BY);
        });
        rawPosition = entry ? entry.start : index.raw.length;
    }
    let low = 0;
    let high = index.toRaw.length;
    while (low < high) {
        const middle = (low + high) >> 1;
        if (index.toRaw[middle] < rawPosition) {
            low = middle + 1;
        } else {
            high = middle;
        }
    }
    return low;
}

function commonTailLength(a, b) {
    let length = 0;
    while (length < a.length && length < b.length && a[a.length - 1 - length] === b[b.length - 1 - length]) {
        length++;
    }
    return length;
}

function commonHeadLength(a, b) {
    let length = 0;
    while (length < a.length && length < b.length && a[length] === b[length]) {
        length++;
    }
    return length;
}

/**
 * Finds the anchored text in a document. Every occurrence of the exact text is a candidate; the one whose
 * surroundings best match the prefix and the suffix wins, then the one nearest to `hint` (where the old CFI landed),
 * then the first. A note gets its whole highlighted range back, a point a 1-character range at its first character.
 * @param {Document} doc
 * @param {{text: ?string, prefix: ?string, suffix: ?string}} anchor
 * @param {'note'|'bookmark'|'position'} kind
 * @param {?Range} hint
 * @returns {Range|null}
 */
export function findQuote(doc, anchor, kind, hint = null) {
    const exact = strip(anchor.text);
    if (!exact || !bodyOf(doc)) {
        return null;
    }
    const index = indexText(doc);
    if (index.nodes.length === 0) {
        return null;
    }
    const hintPosition = hint ? strippedPositionOf(index, hint.startContainer, hint.startOffset) : null;
    // A point's text may have been edited further on: a shorter needle still finds the point
    const needles = kind === 'note' ? [exact] : [exact, exact.slice(0, POINT_MATCH_LENGTH)];
    const prefix = strip(anchor.prefix);
    const suffix = strip(anchor.suffix);
    for (const needle of needles) {
        let best = -1;
        let bestScore = -1;
        let bestDistance = Infinity;
        for (let at = index.text.indexOf(needle); at !== -1; at = index.text.indexOf(needle, at + 1)) {
            const score = commonTailLength(index.text.slice(Math.max(0, at - prefix.length), at), prefix)
                + commonHeadLength(index.text.slice(at + needle.length, at + needle.length + suffix.length), suffix);
            const distance = hintPosition === null ? 0 : Math.abs(at - hintPosition);
            if (score > bestScore || (score === bestScore && distance < bestDistance)) {
                best = at;
                bestScore = score;
                bestDistance = distance;
            }
        }
        if (best === -1) {
            continue;
        }
        const rawStart = index.toRaw[best];
        const rawEnd = kind === 'note' ? index.toRaw[best + needle.length - 1] + 1 : rawStart + 1;
        const start = pointAt(index, rawStart);
        const end = pointAt(index, rawEnd);
        const range = doc.createRange();
        range.setStart(start.node, start.offset);
        range.setEnd(end.node, end.offset);
        return range;
    }
    return null;
}

/**
 * Bookmarks saved before anchors existed have no text, but those made from a paragraph or a selection carry the
 * start of it in their label ("«first 65 characters…»"): enough to find them again.
 */
function labelText(kind, label) {
    const match = kind === 'bookmark' ? /^«([\s\S]+?)…?»$/.exec(label ?? '') : null;
    return match ? match[1] : null;
}

/**
 * Where an anchored item is now. Tries, in order: its CFI, if it still points to its text (or, without any text to
 * compare, at least resolves in its section); its text in its own section; its text in the other sections.
 *
 * @param {object} view the foliate-view, with its book open
 * @param {{cfi: ?string, text: ?string, prefix: ?string, suffix: ?string, section_href: ?string, label?: ?string}} item
 * @param {'note'|'bookmark'|'position'} kind
 * @param {(index: number) => Promise<?Document>} documentOf see sectionDocuments()
 * @returns {Promise<{status: string, update?: object}>}
 *   - "ok": the CFI still points to the anchored text;
 *   - "backfill": the CFI is in place but the anchor is missing or incomplete: `update` holds it;
 *   - "moved": the text was found elsewhere: `update` holds the new CFI and anchor;
 *   - "lost": the text is no longer in the book;
 *   - "unchecked": no text to compare and a CFI that does not resolve: nothing can be said.
 */
export async function locateAnchor(view, item, kind, documentOf) {
    const sections = view.book.sections;
    const anchor = { text: item.text || labelText(kind, item.label), prefix: item.prefix, suffix: item.suffix };
    const hasText = strip(anchor.text) !== '';
    const fresh = (doc, range, index) => {
        const quote = kind === 'note' ? quoteRange(doc, range) : quotePoint(doc, range);
        // A note keeps its own text: it is what the user highlighted
        if (kind === 'note') {
            delete quote.text;
        }
        return { ...quote, section_href: sections[index].id };
    };

    let resolved = null;
    try {
        resolved = item.cfi ? view.resolveCFI(item.cfi) : null;
    } catch (e) {
        resolved = null;
    }
    const cfiIndex = resolved && Number.isInteger(resolved.index) && sections[resolved.index] ? resolved.index : -1;
    const hrefIndex = item.section_href ? sections.findIndex(section => section.id === item.section_href) : -1;
    const index = hrefIndex >= 0 ? hrefIndex : cfiIndex;

    let hint = null;
    if (index >= 0 && cfiIndex === index) {
        const doc = await documentOf(index);
        try {
            hint = doc ? resolved.anchor(doc) : null;
        } catch (e) {
            hint = null;
        }
        if (hint && (!hasText || rangeMatches(doc, hint, anchor, kind))) {
            const complete = hasText && !!item.text && item.prefix != null && item.section_href === sections[index].id
                && (kind !== 'note' || item.suffix != null);
            return complete ? { status: 'ok' } : { status: 'backfill', update: fresh(doc, hint, index) };
        }
    }
    if (!hasText) {
        return { status: 'unchecked' };
    }

    const all = sections.map((section, i) => i);
    const order = index >= 0 ? [index, ...all.filter(i => i !== index)] : all;
    for (const candidate of order) {
        const doc = await documentOf(candidate);
        const range = doc ? findQuote(doc, anchor, kind, candidate === index ? hint : null) : null;
        if (range) {
            return { status: 'moved', update: { ...fresh(doc, range, candidate), cfi: view.getCFI(candidate, range) } };
        }
    }
    return { status: 'lost' };
}

/**
 * A cache of the parsed documents of the book's sections, for one round of checks (each section parsed at most once).
 * @param {object} view
 * @returns {(index: number) => Promise<?Document>}
 */
export function sectionDocuments(view) {
    const documents = new Map();
    return index => {
        if (!documents.has(index)) {
            documents.set(index, Promise.resolve().then(() => view.book.sections[index].createDocument()).catch(() => null));
        }
        return documents.get(index);
    };
}

/**
 * Checks every bookmark and note of a book (see locateAnchor()).
 * @param {object} view the foliate-view, with its book open
 * @param {Array<{kind: 'note'|'bookmark', item: object}>} entries items as the API returns them
 * @returns {Promise<Array<{kind: string, item: object, status: string, update?: object}>>}
 */
export async function checkAnnotations(view, entries) {
    const documentOf = sectionDocuments(view);
    const results = [];
    for (const { kind, item } of entries) {
        results.push({ kind, item, ...(await locateAnchor(view, item, kind, documentOf)) });
    }
    return results;
}

/**
 * Where to open the book: the saved position if it still points to its text, else where that text is now, else the
 * saved fraction of the book (a CFI that no longer resolves would otherwise leave the reader blank).
 * @param {object} view the foliate-view, with its book open
 * @param {?{position: ?string, fraction: ?number, text?: ?string, prefix?: ?string, section_href?: ?string}} progress
 * @returns {Promise<{cfi: string}|{fraction: number}>}
 */
export async function locatePosition(view, progress) {
    // No position: a new book, or one marked read or unread, which opens at its start as before
    if (!progress?.position) {
        return { fraction: 0 };
    }
    const result = await locateAnchor(view, { ...progress, cfi: progress.position }, 'position', sectionDocuments(view));
    if (result.status === 'moved') {
        return { cfi: result.update.cfi };
    }
    if (result.status === 'lost') {
        return { fraction: progress.fraction ?? 0 };
    }
    let resolved = null;
    try {
        resolved = view.resolveCFI(progress.position);
    } catch (e) {
        resolved = null;
    }
    return resolved && view.book.sections[resolved.index] ? { cfi: progress.position } : { fraction: progress.fraction ?? 0 };
}

/**
 * Where to open the book at a note: where its text is now, or the start of its section when it is no longer in the book.
 * @param {object} view the foliate-view, with its book open
 * @param {{cfi: string, text: ?string, prefix: ?string, suffix: ?string, section_href: ?string}} note
 * @returns {Promise<string>} a CFI or an href
 */
export async function locateNote(view, note) {
    const { status, update } = await locateAnchor(view, note, 'note', sectionDocuments(view));
    return status === 'lost' && note.section_href ? note.section_href : update?.cfi ?? note.cfi;
}
