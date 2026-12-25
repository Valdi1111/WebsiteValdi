import * as CFI from "@foliate/epubcfi.js";

/**
 * "Bionic reading": the first letters of each word in bold, in the pages shown by the reader only (the EPUB is never
 * changed).
 *
 * The letters are wrapped in an element of their own, BIONIC_TAG, styled by the theme (bookThemeCss.js): not <span>,
 * whose font size the theme forces, nor <b>, which books style. The wrapping happens when a section has loaded, before
 * its first layout, or on the section already shown when the setting is switched on. Switching it off leaves the
 * wrappers there, without the bold, until the section is loaded again: taking them out one by one can block the page for
 * seconds, because the browser corrects every Range of the document at each change and foliate makes thousands of them.
 *
 * A CFI counts the elements and the characters of the document, so the wrappers would change every position, bookmark
 * and note. ignoreWrappersInCfis() makes the view see through them: a CFI is the same with the setting on or off, and
 * the same as without this module.
 */

export const BIONIC_TAG = 'bionic-start';

const XHTML_NS = 'http://www.w3.org/1999/xhtml';

/** Elements whose text stays as it is (SVG and MathML too, by their namespace) */
const SKIPPED_TAGS = new Set([
    'pre', 'code', 'kbd', 'samp', 'script', 'style', 'textarea', 'select', 'button', 'rt', 'rp', BIONIC_TAG,
]);

/** Elements inside a line of text: what contains them is the block the text belongs to */
const INLINE_TAGS = new Set([
    'a', 'abbr', 'b', 'bdi', 'bdo', 'big', 'cite', 'del', 'dfn', 'em', 'font', 'i', 'ins', 'mark', 'q', 'rb', 'ruby', 's',
    'small', 'span', 'strike', 'strong', 'sub', 'sup', 'time', 'tt', 'u', 'var',
]);

/**
 * A block with more words than this is left as it is. Browsers lay out a block whole, in a time that grows with the
 * square of its pieces: a chapter written as a single <div> with <br/> takes seconds with 20,000 words, and more than a
 * minute with 65,000. Split in paragraphs, the same 65,000 words take one second.
 */
const MAX_WORDS_PER_BLOCK = 8000;

/**
 * Letters of the scripts written with separate letters and with spaces between the words. The others are left as they
 * are: some have no spaces (Chinese, Japanese, Thai), in some a letter changes its shape with the ones around it
 * (Arabic, Devanagari), and an element in the middle of a word would break it.
 */
const LETTER = String.raw`(?=\p{L})[\p{Script=Latin}\p{Script=Greek}\p{Script=Cyrillic}\p{Script=Armenian}\p{Script=Georgian}\p{Script=Hebrew}]\p{M}*`;
/** Inside a word without being letters: the apostrophes and the soft hyphen */
const JOINERS = `'’ʼ\u00AD`;

const RUN = new RegExp(`[\\p{L}\\p{M}\\p{N}${JOINERS}]+`, 'gu');
const LEADING_JOINERS = new RegExp(`^[${JOINERS}]+`, 'u');
const WORD = new RegExp(`^(?:${LETTER}[${JOINERS}]*)+$`, 'u');
const LETTERS = new RegExp(LETTER, 'gu');

/**
 * How many letters of a word are bold: one up to three letters, then half of them, rounded down (40-50%).
 */
const boldLetters = count => (count <= 3 ? 1 : Math.floor(count / 2));

/**
 * The parts of a text to put in bold, as [start, end] offsets.
 *
 * @param {string} text
 * @returns {Array<[number, number]>}
 */
export function wordStarts(text) {
    const starts = [];
    for (const { 0: run, index } of text.matchAll(RUN)) {
        const skipped = LEADING_JOINERS.exec(run)?.[0].length ?? 0;
        const word = run.slice(skipped);
        // Not a number, nor a word with letters of another script
        if (!WORD.test(word)) {
            continue;
        }
        const letters = [...word.matchAll(LETTERS)];
        const last = letters[boldLetters(letters.length) - 1];
        starts.push([index + skipped, index + skipped + last.index + last[0].length]);
    }
    return starts;
}

const isWrapper = node => node?.localName === BIONIC_TAG;

const isWrapped = doc => doc.body.querySelector(BIONIC_TAG) !== null;

/**
 * Wraps the first letters of every word of a document.
 *
 * Each text node stays in its place with the end of its text, and what comes before is put before it: the ranges foliate
 * keeps on the whole body stay right. Ranges inside the text do not: they must be resolved again from their CFI.
 *
 * @param {Document} doc
 */
export function wrapWordStarts(doc) {
    // Already done: the ends of the words would be taken for words
    if (!doc?.body || isWrapped(doc)) {
        return;
    }
    const walker = doc.createTreeWalker(doc.body, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT, node => {
        if (node.nodeType === Node.TEXT_NODE) {
            return NodeFilter.FILTER_ACCEPT;
        }
        return node.namespaceURI !== XHTML_NS || SKIPPED_TAGS.has(node.localName)
            ? NodeFilter.FILTER_REJECT
            : NodeFilter.FILTER_SKIP;
    });
    // The texts with words in them, by block; all read before the document changes under the walker
    const blocks = new Map();
    while (walker.nextNode()) {
        const node = walker.currentNode;
        const starts = wordStarts(node.data);
        if (starts.length === 0) {
            continue;
        }
        let block = node.parentNode;
        while (INLINE_TAGS.has(block.localName)) {
            block = block.parentNode;
        }
        const content = blocks.get(block) ?? { words: 0, texts: [] };
        content.words += starts.length;
        content.texts.push({ node, starts });
        blocks.set(block, content);
    }
    for (const { words, texts } of blocks.values()) {
        if (words <= MAX_WORDS_PER_BLOCK) {
            texts.forEach(({ node, starts }) => wrapText(doc, node, starts));
        }
    }
}

/** Splits a text node, with a wrapper for each [start, end] of its text */
function wrapText(doc, node, starts) {
    const text = node.data;
    const pieces = doc.createDocumentFragment();
    let done = 0;
    for (const [start, end] of starts) {
        if (start > done) {
            pieces.append(text.slice(done, start));
        }
        const wrapper = doc.createElement(BIONIC_TAG);
        wrapper.textContent = text.slice(start, end);
        pieces.append(wrapper);
        done = end;
    }
    node.data = text.slice(done);
    node.before(pieces);
}

/**
 * wrapWordStarts() for a document already shown: the text is split while it has no layout. Browsers apply
 * text-transform: capitalize as they lay a text out, and would take the rest of a split word for a word ("HeLlo").
 *
 * @param {Document} doc
 */
export function wrapShownWordStarts(doc) {
    if (!doc?.body || isWrapped(doc)) {
        return;
    }
    doc.body.style.setProperty('display', 'none', 'important');
    void doc.body.offsetWidth;
    wrapWordStarts(doc);
    doc.body.style.removeProperty('display');
}

/** Node filter of foliate's CFI functions: the children of a wrapper count as children of its parent */
const throughWrappers = node => (isWrapper(node) ? NodeFilter.FILTER_SKIP : NodeFilter.FILTER_ACCEPT);

/**
 * The same range with its ends in text nodes where they were in a wrapper: the wrapper has no place in a CFI. The start
 * of the visible page often is one.
 */
function outOfWrappers(range) {
    if (!isWrapper(range.startContainer) && !isWrapper(range.endContainer)) {
        return range;
    }
    const intoText = (node, offset) => (isWrapper(node)
        ? [node.firstChild, offset > 0 ? node.firstChild.length : 0]
        : [node, offset]);
    const moved = range.cloneRange();
    moved.setStart(...intoText(range.startContainer, range.startOffset));
    moved.setEnd(...intoText(range.endContainer, range.endOffset));
    return moved;
}

/** The text that follows a text node across the border of a wrapper, null when nothing was split there */
function nextPiece(node) {
    const inside = isWrapper(node.parentNode);
    const next = (inside ? node.parentNode : node).nextSibling;
    if (isWrapper(next)) {
        return next.firstChild;
    }
    return inside && next?.nodeType === Node.TEXT_NODE && next.length > 0 ? next : null;
}

/**
 * foliate resolves an offset between two pieces of a split text to the end of the first one. A range must start with
 * the character that follows its CFI, as in the text not split: moves its start to the second piece.
 */
function atNextCharacter(range) {
    const { startContainer, startOffset } = range;
    if (startContainer.nodeType === Node.TEXT_NODE && startOffset === startContainer.length) {
        const next = nextPiece(startContainer);
        if (next) {
            // A collapsed range moves whole
            range.setStart(next, 0);
        }
    }
    return range;
}

/**
 * Makes the CFIs of a view the same with and without the wrappers: getCFI() and resolveCFI(), which every other method
 * of the view uses, are replaced on this instance by ones that pass a node filter to foliate's CFI functions. Nothing
 * changes for a document without wrappers.
 *
 * @param {object} view the foliate-view, with its book open
 */
export function ignoreWrappersInCfis(view) {
    view.getCFI = (index, range) => {
        const section = view.book.sections[index].cfi ?? CFI.fake.fromIndex(index);
        return range ? CFI.joinIndir(section, CFI.fromRange(outOfWrappers(range), throughWrappers)) : section;
    };

    const resolveCFI = view.resolveCFI.bind(view);
    view.resolveCFI = cfi => {
        // The section is resolved in the package document, by foliate; the rest of the path here
        const { index } = resolveCFI(cfi);
        const parts = CFI.parse(cfi);
        (parts.parent ?? parts).shift();
        // An offset left out is 0, but foliate does not find it in a split text
        for (const path of [parts, parts.parent, parts.start, parts.end]) {
            const last = path?.at?.(-1)?.at(-1);
            if (last && last.index % 2) {
                last.offset ??= 0;
            }
        }
        return { index, anchor: doc => atNextCharacter(CFI.toRange(doc, parts, throughWrappers)) };
    };
}
