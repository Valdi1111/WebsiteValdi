const SVG_NS = 'http://www.w3.org/2000/svg';

export const HIGHLIGHT_COLORS = [
    { label: 'Yellow', value: '#ffeb3b' },
    { label: 'Green', value: '#a5d6a7' },
    { label: 'Blue', value: '#90caf9' },
    { label: 'Pink', value: '#f48fb1' },
    { label: 'Orange', value: '#ffcc80' }
];

/** Pixels two boxes of the same line may differ by: a bold font can be a little taller, and boxes have fractions */
const SAME_LINE_TOLERANCE = 2;

/**
 * Joins the boxes that touch on the same line. A range has a box for every piece of text in it: with bionic reading a
 * word is two pieces, and drawn one by one they would show a seam, or an outline around each.
 *
 * @param {DOMRectList|DOMRect[]} rects in the order of the text
 * @returns {Array<{left: number, top: number, right: number, bottom: number, width: number, height: number}>}
 */
export function joinLineRects(rects) {
    const joined = [];
    for (const { left, top, right, bottom } of rects) {
        const last = joined.at(-1);
        const touches = last
            && Math.abs(last.top - top) <= SAME_LINE_TOLERANCE && Math.abs(last.bottom - bottom) <= SAME_LINE_TOLERANCE
            && left <= last.right + 1 && right >= last.left - 1;
        const box = touches ? {
            left: Math.min(last.left, left),
            top: Math.min(last.top, top),
            right: Math.max(last.right, right),
            bottom: Math.max(last.bottom, bottom),
        } : { left, top, right, bottom };
        if (touches) {
            joined.pop();
        }
        joined.push({ ...box, width: box.right - box.left, height: box.bottom - box.top });
    }
    return joined;
}

/**
 * Normalizes any DOM Range (whole page, paragraph element, or text selection)
 * into a 1-character Range positioned at the very first visible character: the first one that is not white space from
 * the start of the range on, in whatever text node it is.
 *
 * @param {Document} doc
 * @param {Range} range
 * @returns {Range}
 */
export function collapseRangeToFirstChar(doc, range) {
    if (!doc || !range) return range;

    const charRange = doc.createRange();
    const { startContainer, startOffset } = range;
    const walker = doc.createTreeWalker(doc.body ?? doc.documentElement, NodeFilter.SHOW_TEXT);
    let node;
    let offset = 0;
    if (startContainer.nodeType === Node.TEXT_NODE) {
        walker.currentNode = startContainer;
        node = startContainer;
        offset = startOffset;
    } else {
        // An element: the first text from the child at the offset on (nextNode() enters the current node)
        const child = startContainer.childNodes[startOffset];
        walker.currentNode = child ?? startContainer;
        node = child?.nodeType === Node.TEXT_NODE ? child : walker.nextNode();
    }

    for (; node; node = walker.nextNode(), offset = 0) {
        const found = node.data.slice(offset).search(/\S/);
        if (found >= 0) {
            charRange.setStart(node, offset + found);
            charRange.setEnd(node, offset + found + 1);
            return charRange;
        }
    }

    // Fallback: collapse original range to start
    charRange.setStart(startContainer, startOffset);
    charRange.collapse(true);
    return charRange;
}

/**
 * Draws a single clickable bookmark ribbon icon right at the start of the bookmarked position.
 * Fallbacks to top-left coordinates if rects are empty.
 *
 * @param {DOMRectList|DOMRect[]} rects
 * @param {Object} options
 * @returns {SVGGElement}
 */
export function drawBookmarkMarker(rects, options = {}) {
    const color = options.color || '#ff4d4f';
    const g = document.createElementNS(SVG_NS, 'g');

    // Default fallback coordinates if rects collection is empty
    let x = 15;
    let y = 15;

    if (rects && rects.length > 0) {
        const first = Array.from(rects).find(r => r.width > 0 || r.height > 0) || rects[0];
        if (first && (first.left || first.top)) {
            x = Math.max(2, first.left - 11);
            y = Math.max(2, first.top - 4);
        }
    }

    // Invisible larger hit-area rect so the small icon is easy to tap on mobile and desktop
    const hitArea = document.createElementNS(SVG_NS, 'rect');
    hitArea.setAttribute('x', String(x - 3));
    hitArea.setAttribute('y', String(y - 2));
    hitArea.setAttribute('width', '16');
    hitArea.setAttribute('height', '20');
    hitArea.setAttribute('fill', 'transparent');
    hitArea.style.pointerEvents = 'auto';
    hitArea.style.cursor = 'pointer';

    // Bookmark ribbon SVG shape (10x15 with V-notch)
    const ribbon = document.createElementNS(SVG_NS, 'path');
    const dRibbon = `M ${x} ${y} h 10 v 15 l -5 -3.5 l -5 3.5 Z`;
    ribbon.setAttribute('d', dRibbon);
    ribbon.setAttribute('fill', color);
    ribbon.setAttribute('fill-opacity', '0.9');
    ribbon.setAttribute('stroke', '#ffffff');
    ribbon.setAttribute('stroke-width', '0.8');
    ribbon.style.pointerEvents = 'auto';
    ribbon.style.cursor = 'pointer';

    const handleClick = (evt) => {
        evt.preventDefault();
        evt.stopPropagation();
        if (typeof options.onClick === 'function') {
            options.onClick();
        }
    };

    hitArea.addEventListener('click', handleClick);
    ribbon.addEventListener('click', handleClick);
    hitArea.addEventListener('touchend', (evt) => evt.stopPropagation());
    ribbon.addEventListener('touchend', (evt) => evt.stopPropagation());

    g.appendChild(hitArea);
    g.appendChild(ribbon);

    return g;
}

/**
 * Finds and returns a 1-character Range positioned strictly at the very beginning
 * of the actual text inside a paragraph or block node.
 *
 * @param {Document} doc
 * @param {HTMLElement} blockNode
 * @returns {Range}
 */
export function getParagraphStartRange(doc, blockNode) {
    const charRange = doc.createRange();
    if (!doc || !blockNode) {
        charRange.setStart(blockNode, 0);
        charRange.collapse(true);
        return charRange;
    }

    // Use a TreeWalker to find the first non-empty text node inside this block
    const walker = doc.createTreeWalker(blockNode, NodeFilter.SHOW_TEXT, {
        acceptNode: (node) => {
            if (node.textContent && node.textContent.trim().length > 0) {
                return NodeFilter.FILTER_ACCEPT;
            }
            return NodeFilter.FILTER_SKIP;
        }
    });

    const firstTextNode = walker.nextNode();
    if (firstTextNode) {
        const text = firstTextNode.textContent;
        const nonSpaceIdx = text.search(/\S/);
        const offset = nonSpaceIdx >= 0 ? nonSpaceIdx : 0;
        charRange.setStart(firstTextNode, offset);
        charRange.setEnd(firstTextNode, Math.min(text.length, offset + 1));
        return charRange;
    }

    // Fallback if no text node is found inside the block
    charRange.setStart(blockNode, 0);
    charRange.collapse(true);
    return charRange;
}
