import * as CFI from "@foliate/epubcfi.js";

/**
 * "Bionic reading": the first letters of each word in bold, in the pages shown by the reader only (the EPUB is never
 * changed).
 *
 * The letters are wrapped in an element of their own, BIONIC_TAG, styled by the theme (bookThemeCss.js): not <span>,
 * whose font size the theme forces, nor <b>, which books style. The wrapping happens when a section has loaded, before
 * its first layout, or on the section already shown when the setting is switched on. Switching it off leaves the
 * wrappers there, without the bold, until the section is loaded again.
 *
 * The pieces of a text of the book are together in one BIONIC_TEXT_TAG, so another strength takes one change per text
 * and not one per word. The browser corrects every Range of the document at each change, and foliate makes tens of
 * thousands of them while the pages are turned: word by word, a chapter of 10,000 words blocked the page for 6 seconds.
 *
 * A CFI counts the elements and the characters of the document, so the wrappers would change every position, bookmark
 * and note. ignoreWrappersInCfis() makes the view see through them: a CFI is the same with the setting on or off, and
 * the same as without this module.
 */

/** The first letters of a word */
export const BIONIC_TAG = 'bionic-start';
/** A whole text of the book, split into the first letters of its words and the rest */
export const BIONIC_TEXT_TAG = 'bionic-text';

const XHTML_NS = 'http://www.w3.org/1999/xhtml';

/** Elements whose text stays as it is (SVG and MathML too, by their namespace) */
const SKIPPED_TAGS = new Set([
    'pre', 'code', 'kbd', 'samp', 'script', 'style', 'textarea', 'select', 'button', 'rt', 'rp',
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

/** How many letters of a word are bold: a percentage of them, rounded down, but at least one */
const boldLetters = (count, percent) => Math.max(1, Math.floor(count * percent / 100));

/**
 * The parts of a text to put in bold, as [start, end] offsets.
 *
 * @param {string} text
 * @param {number} percent how much of each word, from 1 to 100
 * @returns {Array<[number, number]>}
 */
export function wordStarts(text, percent) {
    const starts = [];
    for (const { 0: run, index } of text.matchAll(RUN)) {
        const skipped = LEADING_JOINERS.exec(run)?.[0].length ?? 0;
        const word = run.slice(skipped);
        // Not a number, nor a word with letters of another script
        if (!WORD.test(word)) {
            continue;
        }
        const letters = [...word.matchAll(LETTERS)];
        const last = letters[boldLetters(letters.length, percent) - 1];
        starts.push([index + skipped, index + skipped + last.index + last[0].length]);
    }
    return starts;
}

const isWrapper = node => node?.localName === BIONIC_TAG || node?.localName === BIONIC_TEXT_TAG;

/** The documents already wrapped, with their percentage */
const wrappedAt = new WeakMap();

/**
 * Wraps the first letters of every word of a document, or wraps them again when it was done with another percentage.
 *
 * Ranges inside the text do not hold afterwards: they must be resolved again from their CFI.
 *
 * @param {Document} doc
 * @param {number} percent how much of each word, from 1 to 100
 */
export function wrapWordStarts(doc, percent) {
    if (!doc?.body || wrappedAt.get(doc) === percent) {
        return;
    }
    if (wrappedAt.has(doc)) {
        for (const old of doc.body.querySelectorAll(BIONIC_TEXT_TAG)) {
            const text = old.textContent;
            replaceNode(old, splitText(doc, text, wordStarts(text, percent)));
        }
    } else {
        for (const { node, starts } of textsToWrap(doc, percent)) {
            replaceNode(node, splitText(doc, node.data, starts));
        }
    }
    wrappedAt.set(doc, percent);
}

/**
 * The texts of a document with words to wrap, and where. All read before the document changes under the walker.
 *
 * @returns {Array<{node: Text, starts: Array<[number, number]>}>}
 */
function textsToWrap(doc, percent) {
    const walker = doc.createTreeWalker(doc.body, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT, node => {
        if (node.nodeType === Node.TEXT_NODE) {
            return NodeFilter.FILTER_ACCEPT;
        }
        return node.namespaceURI !== XHTML_NS || SKIPPED_TAGS.has(node.localName)
            ? NodeFilter.FILTER_REJECT
            : NodeFilter.FILTER_SKIP;
    });
    const blocks = new Map();
    while (walker.nextNode()) {
        const node = walker.currentNode;
        const starts = wordStarts(node.data, percent);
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
    return [...blocks.values()].filter(({ words }) => words <= MAX_WORDS_PER_BLOCK).flatMap(({ texts }) => texts);
}

/** A text in a BIONIC_TEXT_TAG, with a BIONIC_TAG around each [start, end] of it */
function splitText(doc, text, starts) {
    const whole = doc.createElement(BIONIC_TEXT_TAG);
    let done = 0;
    for (const [start, end] of starts) {
        if (start > done) {
            whole.append(text.slice(done, start));
        }
        const wrapper = doc.createElement(BIONIC_TAG);
        wrapper.textContent = text.slice(start, end);
        whole.append(wrapper);
        done = end;
    }
    if (done < text.length) {
        whole.append(text.slice(done));
    }
    return whole;
}

/** Not replaceWith(), which removes first: the range foliate keeps on the whole body would lose its last node */
function replaceNode(node, replacement) {
    node.before(replacement);
    node.remove();
}

/**
 * wrapWordStarts() for a document already shown: the text is split while it has no layout. Browsers apply
 * text-transform: capitalize as they lay a text out, and would take the rest of a split word for a word ("HeLlo").
 *
 * @param {Document} doc
 * @param {number} percent
 */
export function wrapShownWordStarts(doc, percent) {
    if (!doc?.body || wrappedAt.get(doc) === percent) {
        return;
    }
    doc.body.style.setProperty('display', 'none', 'important');
    void doc.body.offsetWidth;
    wrapWordStarts(doc, percent);
    doc.body.style.removeProperty('display');
}

/** Node filter of foliate's CFI functions: the children of a wrapper count as children of its parent */
const throughWrappers = node => (isWrapper(node) ? NodeFilter.FILTER_SKIP : NodeFilter.FILTER_ACCEPT);

/** The point of a text node where a point in a wrapper is; any other point as it is */
function intoText(node, offset) {
    while (isWrapper(node)) {
        const child = node.childNodes[offset];
        node = child ?? node.lastChild;
        offset = child ? 0 : (isWrapper(node) ? node.childNodes : node).length;
    }
    return [node, offset];
}

/**
 * The same range with its ends in text nodes where they were in a wrapper: the wrapper has no place in a CFI. The start
 * of the visible page often is one.
 */
function outOfWrappers(range) {
    if (!isWrapper(range.startContainer) && !isWrapper(range.endContainer)) {
        return range;
    }
    const moved = range.cloneRange();
    moved.setStart(...intoText(range.startContainer, range.startOffset));
    moved.setEnd(...intoText(range.endContainer, range.endOffset));
    return moved;
}

/** The piece of a split text that follows another one, null after the last and in a text not split */
function nextPiece(node) {
    const { parentNode } = node;
    const next = isWrapper(parentNode) ? (parentNode.localName === BIONIC_TAG ? parentNode : node).nextSibling : null;
    return isWrapper(next) ? next.firstChild : next;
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
