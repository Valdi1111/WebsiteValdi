/**
 * The pictures of a book in the pages of the reader: the ones alone on their lines keep the alignment the book gives
 * them, and one alone in its file (a cover, an illustration) takes the whole page.
 *
 * CSS cannot tell a block with a picture and nothing else from one with text too, so markPictures() writes it in
 * attributes of the document shown; they change no CFI. The rules are in PICTURE_CSS and, for the alignment of the
 * text, in bookThemeCss.js.
 */

/** On the elements with a picture and no text; "page" on the root of a file that is only a picture */
export const PICTURE_ATTRIBUTE = 'data-reader-picture';

const PAGE = `html[${PICTURE_ATTRIBUTE}="page"]`;

export const PICTURE_CSS = `
    /* A file that is only a picture: over both columns, in the middle of the page, with nothing around it that could
       push it on to a second page. As large as the page, but not enlarged. max-height is foliate's, and lower */
    ${PAGE} {
        column-count: 1 !important;
    }
    ${PAGE} body, ${PAGE} [${PICTURE_ATTRIBUTE}], ${PAGE} br {
        margin: 0 !important;
        padding: 0 !important;
        border: 0 !important;
        width: auto !important;
        max-width: none !important;
        height: auto !important;
        min-height: 0 !important;
        float: none !important;
        position: static !important;
        text-indent: 0 !important;
        font-size: 0 !important;
        line-height: 0 !important;
    }
    ${PAGE} :is(img, svg):not(svg *) {
        --height: min(var(--reader-page-height), var(--reader-picture-height, var(--reader-page-height)));
        display: block !important;
        width: auto !important;
        height: auto !important;
        min-height: var(--height) !important;
        margin: calc((var(--reader-page-height) - var(--height)) / 2) auto 0 !important;
        padding: 0 !important;
        border: 0 !important;
        float: none !important;
        position: static !important;
    }
`;

/** Whether an element has text of its own or in what it contains, apart from the drawings (their titles) */
function hasText(element) {
    const walker = element.ownerDocument.createTreeWalker(element, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT, node =>
        (node.nodeType === Node.TEXT_NODE
            ? node.data.trim() ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_SKIP
            : /^(svg|script|style)$/i.test(node.localName) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_SKIP));
    return walker.nextNode() !== null;
}

/** Whether the lines of a section are vertical. Firefox gives no style to a frame that is hidden, as this one is now */
function isVertical(doc) {
    const { frameElement } = doc.defaultView;
    const display = frameElement?.style.display;
    frameElement?.style.setProperty('display', 'block');
    const { writingMode } = doc.defaultView.getComputedStyle(doc.body);
    frameElement?.style.setProperty('display', display);
    return writingMode.startsWith('vertical');
}

/**
 * Marks the elements of a section that contain pictures and no text. To be called once, when its pictures are loaded
 * and before its first layout.
 *
 * @param {Document} doc
 */
export function markPictures(doc) {
    if (!doc?.body) {
        return;
    }
    const pictures = [...doc.body.querySelectorAll('img, svg')].filter(picture => !picture.parentElement.closest('svg'));
    const withText = new Map();
    for (const picture of pictures) {
        for (let element = picture.parentElement; element !== doc.documentElement; element = element.parentElement) {
            if (!withText.has(element)) {
                withText.set(element, hasText(element));
            }
            if (withText.get(element)) {
                break;
            }
            element.setAttribute(PICTURE_ATTRIBUTE, '');
        }
    }
    // With vertical lines the page has other sides: foliate fits the picture to it
    if (pictures.length === 1 && doc.body.hasAttribute(PICTURE_ATTRIBUTE) && !isVertical(doc)) {
        const [picture] = pictures;
        const height = picture.naturalHeight || picture.viewBox?.baseVal?.height;
        if (height) {
            picture.style.setProperty('--reader-picture-height', `${height}px`);
        }
        // "none" stretches the drawing to its box, which is now the page
        if (picture.getAttribute('preserveAspectRatio') === 'none') {
            picture.setAttribute('preserveAspectRatio', 'xMidYMid meet');
        }
        doc.documentElement.setAttribute(PICTURE_ATTRIBUTE, 'page');
    }
}

/**
 * Tells a section how tall a page is. In the continuous scroll it also keeps the pictures within the window, which
 * foliate does only in the pages.
 *
 * @param {Document} doc
 * @param {import("./bookLayout.js").PageLayout} layout
 */
export function fitPictures(doc, { pageHeight, scrolled }) {
    if (!doc?.body) {
        return;
    }
    doc.documentElement.style.setProperty('--reader-page-height', `${pageHeight}px`);
    if (scrolled) {
        for (const picture of doc.body.querySelectorAll('img, svg, video')) {
            picture.style.setProperty('max-height', `${pageHeight}px`, 'important');
            picture.style.setProperty('object-fit', 'contain', 'important');
        }
    }
}
