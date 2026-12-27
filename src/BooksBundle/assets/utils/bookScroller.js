/**
 * The continuous scroll: a renderer for foliate's view that shows the files of a book one under the other, where
 * foliate's own paginator shows one at a time. It has the part of the paginator's interface that the view and the reader
 * use (goTo, next, prev, getContents, the "load", "create-overlayer" and "relocate" events...), and nothing of the view
 * knows the difference (see bookRenderers.js).
 *
 * The browser scrolls, natively. A canvas as tall as the whole book has a place for each file: its real height once it
 * has been loaded, an estimate from its size in bytes before. Only the files near the window are loaded, each in an
 * iframe of its own, as foliate does, and they are dropped when they are far away.
 *
 * What the reader sees never moves by itself. A height that becomes known above the window, a picture or a font that
 * arrives late, another font size: the files have absolute positions, and after each change they are placed again around
 * the line that was at the top of the window (the anchor), which stays where it was on the canvas. The scroll offset is
 * not touched, because that would stop the momentum of a finger or fight with the scrollbar. The canvas then no longer
 * starts at 0, and that is put right when nothing moves (#settle).
 */

/** Pixels between the top of the window and the line a jump goes to; the position of the reader is the line there */
const READING_LINE = 12;

/** How many windows are loaded before the first and after the last pixel shown, and how far a file must be to go */
const LOADED_BEFORE = 2;
const LOADED_AFTER = 3;
const KEPT = 6;

/** Milliseconds without movement after which the scroll is over */
const REST = 150;
/** How often the position is told while scrolling */
const TOLD_EVERY = 250;
/** Milliseconds before a file that could not be loaded is tried again */
const RETRY = 5000;
const TURN_TIME = 300;

/** A file smaller than this is most often a picture alone, which takes a window */
const SMALL_FILE = 3000;
/** Pixels of height for each byte of a file, times the width of the text: refined with the files loaded */
const FIRST_DENSITY = 430;
const FAILED_HEIGHT = 200;

const PICTURES = 'img, svg, video, object, iframe, canvas';

const setImportant = (element, styles) => Object.entries(styles)
    .forEach(([name, value]) => element.style.setProperty(name, value, 'important'));

const isText = node => node.nodeType === Node.TEXT_NODE || node.nodeType === Node.CDATA_SECTION_NODE;

/** The box of a node in its document; null when it takes no room */
function boxOf(node, ruler) {
    if (!isText(node)) {
        const box = node.getBoundingClientRect?.();
        return box && (box.height > 0 || box.width > 0) ? box : null;
    }
    if (!node.data.trim()) {
        return null;
    }
    ruler.selectNodeContents(node);
    const box = ruler.getBoundingClientRect();
    return box.height > 0 ? box : null;
}

/** The offset of the first character of a text on a line that starts at y or lower; null when there is none */
function firstLineFrom(text, y, ruler) {
    const topAt = offset => {
        ruler.setStart(text, offset);
        ruler.setEnd(text, offset + 1);
        const box = ruler.getClientRects()[0];
        return box && box.height > 0 ? box.top : null;
    };
    let low = 0;
    let high = text.length;
    while (low < high) {
        const middle = (low + high) >> 1;
        let known = middle;
        // The spaces at the end of a line have no box
        while (known < high && topAt(known) === null) {
            known += 1;
        }
        if (known === high || topAt(known) >= y) {
            high = middle;
        } else {
            low = known + 1;
        }
    }
    while (low < text.length && !text.data[low].trim()) {
        low += 1;
    }
    return low < text.length ? low : null;
}

/**
 * A place in a document is a character of a text, or an element with offset 0. Never an element with the offset of a
 * child: a CFI, which is what becomes of it, drops that offset, and would lead to the start of the element, for the
 * body the start of the file.
 *
 * @typedef {[Node, number]} Place
 */

/**
 * The first place of a document from y down: a line of text or a picture that starts there, or a picture that starts
 * above but is still what fills the window.
 *
 * @param {Document} doc
 * @param {number} y pixels from the top of the document
 * @param {number} [much] how much of a picture must be left, in pixels, for it to count when it starts above
 * @returns {?Place}
 */
function placeAt(doc, y, much = Infinity) {
    const ruler = doc.createRange();

    const search = parent => {
        const nodes = parent.childNodes;
        let from = 0;
        // Paragraphs come one under the other: no need to look at the hundreds above
        if (nodes.length > 40) {
            let to = nodes.length;
            while (from < to) {
                const middle = (from + to) >> 1;
                let known = middle;
                let box = null;
                while (known < to && !(box = boxOf(nodes[known], ruler))) {
                    known += 1;
                }
                if (known === to || box.bottom > y) {
                    to = middle;
                } else {
                    from = known + 1;
                }
            }
            from = Math.max(0, from - 2);
        }
        for (let i = from; i < nodes.length; i += 1) {
            const node = nodes[i];
            if ((!isText(node) && node.nodeType !== Node.ELEMENT_NODE) || /^(script|style)$/i.test(node.localName ?? '')) {
                continue;
            }
            const box = boxOf(node, ruler);
            if (!box || box.bottom <= y) {
                continue;
            }
            if (isText(node)) {
                const offset = firstLineFrom(node, y, ruler);
                if (offset !== null) {
                    return [node, offset];
                }
            } else if (node.matches(PICTURES)) {
                if (box.top >= y || box.bottom - y >= much) {
                    return [node, 0];
                }
            } else {
                const place = search(node);
                if (place) {
                    return place;
                }
            }
        }
        return null;
    };
    return search(doc.body);
}

/**
 * The last place of a document: its last character, or a picture after it.
 *
 * @param {Document} doc
 * @returns {?Place} null when nothing in it can be seen
 */
function lastPlaceOf(doc) {
    const ruler = doc.createRange();
    const walker = doc.createTreeWalker(doc.body, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT, node =>
        // What is inside a drawing is not a place of the text
        (node.parentElement.closest('svg') ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT));
    while (walker.lastChild()) {
        // Down to the last node
    }
    for (let node = walker.currentNode; node && node !== doc.body; node = walker.previousNode()) {
        if ((isText(node) || node.matches(PICTURES)) && boxOf(node, ruler)) {
            return isText(node) ? [node, node.data.trimEnd().length - 1] : [node, 0];
        }
    }
    return null;
}

/** The top of the place where a range starts, in its document */
function topOf({ startContainer: node, startOffset: offset }) {
    // What a range from outside can start with: a child of an element
    let target = offset > 0 && !isText(node) ? node.childNodes[offset] ?? node : node;
    if (isText(target)) {
        const start = target === node ? Math.min(offset, Math.max(0, node.length - 1)) : 0;
        const range = node.ownerDocument.createRange();
        range.setStart(target, start);
        range.setEnd(target, Math.min(start + 1, target.length));
        target = range;
    }
    const boxes = [...target.getClientRects?.() ?? []];
    const box = boxes.find(({ width, height }) => width > 0 && height > 0) ?? boxes[0];
    // An element that takes no room (<a id="note"/>): where what contains it starts
    return box?.top ?? (target.parentElement ?? target.startContainer?.parentElement)?.getBoundingClientRect().top ?? 0;
}

/** One file of the book, and its place on the canvas */
class BookFile {
    /** Pixels from the start of the canvas */
    top = 0;
    height = 0;
    /** The height is the real one, not an estimate */
    measured = false;
    /** null until it is loaded, or fails */
    box = null;
    frame = null;
    doc = null;
    overlayer = null;
    failedAt = null;

    constructor(index, section) {
        this.index = index;
        this.section = section;
        // A file out of the reading order (linear="no") is shown only when a link or the contents lead to it
        this.inOrder = section.linear !== 'no';
        this.shown = this.inOrder;
    }

    get bottom() {
        return this.top + this.height;
    }
}

export class BookScroller extends HTMLElement {
    scrolled = true;
    /** What tells it from the scroll of foliate's paginator, which stops at the end of each file */
    continuous = true;

    #files = [];
    #canvas = document.createElement('div');
    /** In the middle of the window, while what should be there is not loaded yet */
    #sign = document.createElement('div');
    #layout = { textWidth: 0, gap: 0, margin: 0 };
    /** See FIRST_DENSITY */
    #density = FIRST_DENSITY;

    /**
     * What stays still: `place` (a Range or an Element of the file), or the part of its height, is `at` pixels from the
     * start of the canvas
     */
    #anchor = null;
    /** The file at the top of the window */
    #current = null;

    #loading = null;
    /** The file whose frame is loading: a frame taken out of the page never says that it has loaded */
    #loadingFile = null;
    #stopLoading = null;
    #jump = 0;
    #destroyed = false;

    #moving = false;
    #fingerDown = false;
    #scrollbarHeld = false;
    #turning = null;
    /** The offset set by this class, whose event is not a movement of the reader */
    #placedAt = null;
    #frameRequest = null;
    #restTimer = null;
    #retryTimer = null;
    #tellTimer = null;
    #toldAt = 0;
    /** The last movement ended on a file not loaded yet, so there was no place to tell */
    #untold = false;

    connectedCallback() {
        Object.assign(this.style, {
            display: 'block',
            boxSizing: 'border-box',
            position: 'relative',
            width: '100%',
            height: '100%',
            overflowX: 'hidden',
            overflowY: 'scroll',
            overflowAnchor: 'none',
            overscrollBehavior: 'contain',
        });
        Object.assign(this.#canvas.style, { position: 'relative', width: '100%', overflow: 'hidden' });
        Object.assign(this.#sign.style, {
            position: 'absolute', left: '0', width: '100%', textAlign: 'center', pointerEvents: 'none',
            opacity: '0', visibility: 'hidden',
        });
        this.#sign.textContent = 'Loading…';
        this.#canvas.append(this.#sign);
        this.append(this.#canvas);
        this.addEventListener('scroll', this.#onScroll, { passive: true });
        // On the scrollbar: the page behind it must not be moved while it is held
        this.addEventListener('pointerdown', event => {
            this.#scrollbarHeld = event.target === this && event.offsetX >= this.clientWidth;
        });
        window.addEventListener('pointerup', this.#releaseScrollbar);
        window.addEventListener('pointermove', this.#releaseScrollbar);
        this.#listenToFingers(this);
    }

    // ----- The interface of foliate's paginator

    open(book) {
        this.#files = book.sections.map((section, index) => new BookFile(index, section));
        this.#estimate();
        this.#stack(this.#files[0]);
    }

    destroy() {
        this.#destroyed = true;
        this.#jump += 1;
        cancelAnimationFrame(this.#frameRequest);
        clearTimeout(this.#restTimer);
        clearTimeout(this.#retryTimer);
        clearTimeout(this.#tellTimer);
        window.removeEventListener('pointerup', this.#releaseScrollbar);
        window.removeEventListener('pointermove', this.#releaseScrollbar);
        this.#files.forEach(file => this.#unload(file));
        this.#stopLoading?.();
        this.#files = [];
        this.#anchor = null;
        this.#current = null;
    }

    /** The files loaded, the one at the top of the window first */
    getContents() {
        const loaded = this.#files.filter(({ doc }) => doc);
        return [
            ...loaded.filter(file => file === this.#current),
            ...loaded.filter(file => file !== this.#current),
        ].map(({ index, doc, overlayer }) => ({ index, doc, overlayer }));
    }

    /** The height of the window */
    get size() {
        return this.clientHeight;
    }

    /** The height of the file at the top of the window */
    get viewSize() {
        return this.#current?.height ?? 0;
    }

    /** The top of the window, from the start of that file */
    get start() {
        return this.scrollTop - (this.#current?.top ?? 0);
    }

    get end() {
        return this.start + this.size;
    }

    /**
     * The reader writes the styles in each document by itself, right after this: once it has, before the next frame,
     * everything is measured again.
     */
    setStyles() {
        queueMicrotask(() => !this.#destroyed && this.render());
    }

    /**
     * The line that stays still, for a change that replaces the text it is in: getLine() before, holdLine() after with
     * the same place in the new text.
     *
     * @returns {?{index: number, range: Range}}
     */
    getLine() {
        const { file, place } = this.#anchor ?? {};
        return place?.startContainer ? { index: file.index, range: place } : null;
    }

    holdLine(range) {
        if (this.#anchor?.place) {
            this.#anchor.place = range;
        }
        this.render();
    }

    /**
     * @param {{index: number, anchor?: (doc: Document) => *}} target anchor: an Element, a Range, or a part of the
     *     file from 0 to 1
     */
    async goTo(target) {
        const { index, anchor } = await target ?? {};
        const file = this.#files[index];
        if (!file || this.#destroyed) {
            return;
        }
        this.#jump += 1;
        const jump = this.#jump;
        this.#turning?.();
        if (!file.doc) {
            await this.#load(file);
            if (jump !== this.#jump || !file.doc) {
                return;
            }
        }
        // Also what has begun meanwhile: it would go on writing its own offset
        this.#turning?.();
        this.#current = file;
        this.#show(file, typeof anchor === 'function' ? anchor(file.doc) : anchor);
        this.#tell('navigation');
        this.#loadNearby();
    }

    async scrollToAnchor(place) {
        if (this.#current?.doc) {
            this.#show(this.#current, place);
            this.#tell('navigation');
        }
    }

    next(distance = this.size) {
        return this.#turn(distance);
    }

    prev(distance = this.size) {
        return this.#turn(-distance);
    }

    /** After a change in the documents that the reader has made: everything is measured again */
    render() {
        this.#files.forEach(file => file.doc && this.#measure(file));
        this.#hold();
        this.#tell('anchor');
    }

    /**
     * @param {import("./bookLayout.js").PageLayout} layout
     */
    setLayout({ textWidth, gap, margin }) {
        const { textWidth: width, gap: side, margin: above } = this.#layout;
        if (textWidth === width && gap === side && margin === above) {
            return;
        }
        this.#layout = { textWidth, gap, margin };
        this.#files.forEach(file => {
            if (file.doc) {
                this.#lay(file);
                this.#measure(file);
            } else {
                file.measured = false;
            }
        });
        this.#estimate();
        this.#hold();
        this.#tell('anchor');
        this.#loadNearby();
    }

    // ----- The canvas

    /** Heights for the files that have none yet */
    #estimate() {
        const known = this.#files.filter(({ doc, section }) => doc && section.size >= SMALL_FILE);
        const bytes = known.reduce((sum, { section }) => sum + section.size, 0);
        const width = this.#layout.textWidth || 1;
        if (bytes > 0) {
            this.#density = known.reduce((sum, { height }) => sum + height, 0) * width / bytes;
        }
        for (const file of this.#files) {
            if (!file.shown) {
                file.height = 0;
            } else if (!file.measured) {
                file.height = file.section.size < SMALL_FILE
                    ? this.clientHeight
                    : Math.max(this.clientHeight / 2, file.section.size * this.#density / width);
            }
        }
    }

    /** Puts the files one under the other, starting from one that keeps its place */
    #stack(fixed) {
        if (!fixed) {
            return;
        }
        for (let i = fixed.index - 1; i >= 0; i -= 1) {
            this.#files[i].top = this.#files[i + 1].top - this.#files[i].height;
        }
        for (let i = fixed.index + 1; i < this.#files.length; i += 1) {
            this.#files[i].top = this.#files[i - 1].bottom;
        }
        this.#files.forEach(({ box, top }) => box && (box.style.top = `${top}px`));
        // While something moves the canvas does not get shorter than the window: the browser would scroll back
        const end = this.#files.at(-1).bottom;
        this.#canvas.style.height = `${Math.max(end, this.#moving ? this.scrollTop + this.clientHeight : 0)}px`;
    }

    /** Where the anchor is now in its file, from its top */
    #anchorOffset() {
        const { file, place, part } = this.#anchor;
        return place ? this.#layout.margin + topOf(place) : part * file.height;
    }

    /** After a change of heights: the files go where the anchor stays still */
    #hold() {
        if (this.#anchor) {
            const { file, at } = this.#anchor;
            file.top = at - this.#anchorOffset();
            this.#stack(file);
        } else {
            this.#stack(this.#files[0]);
        }
    }

    /** Takes the first line in the window as the anchor */
    #look() {
        const line = this.scrollTop + READING_LINE;
        const end = this.scrollTop + this.clientHeight;
        const first = this.#files.find(file => file.shown && file.bottom > line) ?? this.#files.findLast(file => file.shown);
        if (!first) {
            return;
        }
        this.#current = first;
        const holdOn = (file, place) => {
            const range = file.doc.createRange();
            range.setStart(...place);
            this.#anchor = { file, place: range };
            this.#anchor.at = file.top + this.#anchorOffset();
        };
        for (const file of this.#files.slice(first.index)) {
            if (!file.shown) {
                continue;
            }
            if (file.top >= end || !file.doc) {
                break;
            }
            const place = placeAt(file.doc, line - file.top - this.#layout.margin - 1, this.clientHeight / 2);
            if (place) {
                holdOn(file, place);
                // The picture or the blank above it are not what is being read
                if (this.#anchor.at < end) {
                    this.#current = file;
                }
                return;
            }
        }
        // The last line of a file is leaving the window, and the next file is not there yet
        const last = first.doc && lastPlaceOf(first.doc);
        if (last) {
            holdOn(first, last);
            return;
        }
        this.#anchor = {
            file: first,
            part: first.height > 0 ? Math.max(0, Math.min((this.scrollTop - first.top) / first.height, 1)) : 0,
            at: Math.max(first.top, Math.min(this.scrollTop, first.bottom)),
        };
    }

    /** Not at once: a file most often takes less than the time to notice */
    #showSign() {
        const middle = this.scrollTop + this.clientHeight / 2;
        const waiting = this.#files.some(file => file.shown && !file.doc && file.failedAt === null
            && file.top <= middle && file.bottom > middle);
        this.#sign.style.top = `${middle}px`;
        this.#sign.style.transition = waiting ? 'opacity 0.2s 0.3s, visibility 0s 0.3s' : 'none';
        this.#sign.style.opacity = waiting ? '0.6' : '0';
        this.#sign.style.visibility = waiting ? 'visible' : 'hidden';
    }

    #scrollTo(offset) {
        this.scrollTop = offset;
        this.#placedAt = this.scrollTop;
    }

    /** Makes the canvas start with the first file again, moving everything on it and the window together */
    #settle() {
        this.#estimate();
        this.#hold();
        const shift = Math.round(this.#files[0]?.top ?? 0);
        if (shift === 0) {
            return;
        }
        const wanted = this.scrollTop - shift;
        const move = distance => {
            this.#files.forEach(file => {
                file.top += distance;
            });
            if (this.#anchor) {
                this.#anchor.at += distance;
            }
        };
        move(-shift);
        this.#canvas.style.height = `${this.#files.at(-1).bottom}px`;
        this.#scrollTo(wanted);
        // The browser rounds the offset to the pixels of the screen
        const rounded = this.scrollTop - wanted;
        if (Math.abs(rounded) < 1) {
            move(rounded);
        }
        this.#stack(this.#files[0]);
    }

    /** Goes to a place of a file that is loaded */
    #show(file, place) {
        this.#moving = false;
        this.#files[0].top = 0;
        this.#estimate();
        this.#stack(this.#files[0]);
        const { margin } = this.#layout;
        const line = typeof place === 'number' || !place ? null : this.#asRange(file, place);
        let offset;
        if (line) {
            offset = margin + topOf(line) - READING_LINE;
            // The first line of a file is shown with what is above it: the blank before a title, an ornament
            const first = placeAt(file.doc, -Infinity);
            if (offset < this.clientHeight && (!first || line.comparePoint(...first) >= 0)) {
                offset = 0;
            }
        } else {
            offset = place === 1 ? Math.max(0, file.height - this.clientHeight) : (place || 0) * file.height;
        }
        this.#scrollTo(file.top + offset);
        if (line) {
            // Until the reader moves, the position is this very place, not the start of the line it is in: another
            // layout, or the pages, would have it elsewhere
            this.#anchor = { file, place: line };
            this.#anchor.at = file.top + this.#anchorOffset();
        } else if (offset === 0) {
            // What may still come above the first line belongs to the page too
            this.#anchor = { file, part: 0, at: file.top };
        } else {
            this.#look();
        }
        this.#current = file;
        this.#showSign();
    }

    /** A place as a collapsed Range, which goes with the text when it changes */
    #asRange({ doc }, place) {
        const range = doc.createRange();
        if (place.startContainer) {
            range.setStart(place.startContainer, place.startOffset);
        } else {
            range.setStart(place, 0);
        }
        range.collapse(true);
        return range;
    }

    // ----- Loading

    /** The next file to load: what is on the screen first, then what comes after it, then what is before it */
    #nextToLoad() {
        const { scrollTop: start, clientHeight: size } = this;
        const now = performance.now();
        const missing = this.#files.filter(file => file.shown && !file.doc
            && (file.failedAt === null || now - file.failedAt > RETRY)
            && file.top < start + size * (1 + LOADED_AFTER) && file.bottom > start - size * LOADED_BEFORE);
        return missing.find(file => file.bottom > start) ?? missing.at(-1);
    }

    async #loadNearby() {
        // Before the first jump the window is at the start of the book, where the reader most often is not: what is
        // there would only make the right file wait
        while (this.#current && !this.#loading && !this.#destroyed) {
            const file = this.#nextToLoad();
            if (!file) {
                return;
            }
            await this.#load(file);
        }
    }

    /** One at a time: foliate's loader counts the files that share a style sheet or a picture only if so */
    async #load(file) {
        while (this.#loading) {
            await this.#loading;
        }
        if (file.doc || this.#destroyed) {
            return;
        }
        this.#loading = this.#loadFile(file);
        try {
            await this.#loading;
        } finally {
            this.#loading = null;
        }
    }

    async #loadFile(file) {
        let source = null;
        try {
            source = await file.section.load();
        } catch (e) {
            console.warn(`Could not load the file ${file.index} of the book:`, e);
        }
        if (this.#destroyed) {
            if (source) {
                file.section.unload?.();
            }
            return;
        }
        this.#removeBox(file);
        file.box = document.createElement('div');
        Object.assign(file.box.style, { position: 'absolute', left: '0', width: '100%', top: `${file.top}px` });
        if (!source) {
            this.#fail(file);
            return;
        }

        const frame = document.createElement('iframe');
        // As foliate's: scripts are needed for the events, because of a bug of WebKit (218086)
        frame.setAttribute('sandbox', 'allow-same-origin allow-scripts');
        frame.setAttribute('scrolling', 'no');
        Object.assign(frame.style, {
            display: 'block', width: '100%', height: `${this.clientHeight}px`, border: '0', visibility: 'hidden',
        });
        // The frame and the drawings over it, whose coordinates are the ones of the document
        const page = document.createElement('div');
        Object.assign(page.style, { position: 'absolute', left: '0', width: '100%' });
        page.append(frame);
        file.box.append(page);

        this.#loadingFile = file;
        await new Promise(resolve => {
            this.#stopLoading = resolve;
            frame.addEventListener('load', resolve, { once: true });
            frame.src = source;
            // In the order of the book, for the screen readers
            const after = this.#files.slice(file.index + 1).find(({ box }) => box);
            this.#canvas.insertBefore(file.box, after?.box ?? null);
        });
        this.#loadingFile = this.#stopLoading = null;
        const doc = frame.contentDocument;
        if (this.#destroyed || !doc?.body) {
            file.section.unload?.();
            if (!this.#destroyed) {
                this.#fail(file);
            }
            return;
        }
        if (doc.defaultView.getComputedStyle(doc.body).writingMode.startsWith('vertical')) {
            // It scrolls sideways: this renderer is not for this book, and whoever listens puts another one here
            file.section.unload?.();
            this.#removeBox(file);
            file.failedAt = performance.now();
            this.dispatchEvent(new CustomEvent('vertical'));
            return;
        }
        file.frame = frame;
        file.page = page;
        file.doc = doc;
        file.failedAt = null;
        file.shown = true;
        this.#listen(file);
        this.dispatchEvent(new CustomEvent('load', { detail: { doc, index: file.index } }));
        this.#lay(file);
        this.#measure(file);
        this.dispatchEvent(new CustomEvent('create-overlayer', {
            detail: {
                doc,
                index: file.index,
                attach: overlayer => {
                    file.overlayer = overlayer;
                    page.append(overlayer.element);
                },
            },
        }));

        const wasPart = this.#anchor?.file === file;
        this.#hold();
        if (wasPart) {
            // The window was on a blank: now there is a line to hold on to, and the movement that led here to tell
            this.#look();
            this.#tell(this.#moving ? 'scrolling' : this.#untold ? 'scroll' : 'anchor');
        }
        frame.style.visibility = '';
        this.#showSign();

        // Its own observer: the one of the page does not see into a frame in Firefox (1832939)
        file.observer = new doc.defaultView.ResizeObserver(() => this.#resized(file));
        file.observer.observe(doc.body);
        file.observer.observe(doc.documentElement);
        doc.fonts?.ready.then(() => this.#resized(file));
    }

    /** Pictures and fonts that arrive late, or styles the reader has changed */
    #resized(file) {
        if (file.doc && this.#measure(file)) {
            this.#hold();
            this.#loadNearby();
            clearTimeout(this.#tellTimer);
            this.#tellTimer = setTimeout(() => this.#tell('anchor'), REST);
        }
    }

    /** While a finger is down, or once it has moved, what this class was doing by itself stops */
    #listenToFingers(target) {
        const down = () => {
            this.#fingerDown = true;
            this.#turning?.();
        };
        const up = event => {
            this.#fingerDown = event.touches.length > 0;
        };
        target.addEventListener('touchstart', down, { passive: true });
        target.addEventListener('touchend', up, { passive: true });
        target.addEventListener('touchcancel', up, { passive: true });
        target.addEventListener('wheel', () => this.#turning?.(), { passive: true });
    }

    #listen({ doc }) {
        this.#listenToFingers(doc);
        doc.addEventListener('pointermove', this.#releaseScrollbar, { passive: true });
        // Each file has a selection of its own: a new one replaces the others
        doc.addEventListener('pointerdown', () => this.#files.forEach(other => {
            if (other.doc && other.doc !== doc) {
                other.doc.getSelection()?.removeAllRanges();
            }
        }), { passive: true });
    }

    #fail(file) {
        file.failedAt = performance.now();
        file.box.textContent = 'This part of the book could not be loaded.';
        Object.assign(file.box.style, {
            height: `${FAILED_HEIGHT}px`, lineHeight: `${FAILED_HEIGHT}px`, textAlign: 'center', opacity: '0.6',
        });
        const after = this.#files.slice(file.index + 1).find(({ box }) => box);
        this.#canvas.insertBefore(file.box, after?.box ?? null);
        file.height = FAILED_HEIGHT;
        file.measured = true;
        this.#hold();
        clearTimeout(this.#retryTimer);
        this.#retryTimer = setTimeout(() => this.#loadNearby(), RETRY + 100);
    }

    /** The width of the text in a document, as foliate does in its own scroll */
    #lay({ doc, page }) {
        const { textWidth, gap, margin } = this.#layout;
        page.style.top = `${margin}px`;
        setImportant(doc.documentElement, {
            'box-sizing': 'border-box',
            padding: `0 ${gap}px`,
            margin: '0',
            border: '0',
            width: 'auto',
            height: 'auto',
            'min-height': '0',
            'max-height': 'none',
            columns: 'auto',
            position: 'static',
            'overflow-wrap': 'break-word',
        });
        setImportant(doc.body, {
            'max-width': `${textWidth}px`,
            'max-height': 'none',
            margin: '0 auto',
        });
    }

    /** @returns {boolean} whether the height has changed */
    #measure(file) {
        const height = file.doc.documentElement.getBoundingClientRect().height;
        const whole = height + 2 * this.#layout.margin;
        file.overlayer?.redraw();
        // Also when the height is known from the last time the file was loaded: the frame is a new one
        file.frame.style.height = `${height}px`;
        file.box.style.height = `${whole}px`;
        if (file.measured && file.height === whole) {
            return false;
        }
        file.height = whole;
        file.measured = true;
        return true;
    }

    #removeBox(file) {
        file.box?.remove();
        file.box = null;
    }

    #unload(file) {
        if (file.doc) {
            this.dispatchEvent(new CustomEvent('unload', { detail: { doc: file.doc, index: file.index } }));
            file.observer?.disconnect();
            file.section.unload?.();
        }
        this.#removeBox(file);
        file.frame = file.page = file.doc = file.overlayer = file.observer = null;
        // Its height stays known: nothing moves when it goes
        if (!file.inOrder) {
            file.shown = false;
        }
    }

    #unloadFar() {
        const far = KEPT * this.clientHeight;
        this.#files.filter(file => file.box && file !== this.#loadingFile
            && (file.bottom < this.scrollTop - far || file.top > this.scrollTop + this.clientHeight + far)
            && !(file.doc && file.doc.getSelection()?.type === 'Range'))
            .forEach(file => this.#unload(file));
    }

    // ----- Movement

    #onScroll = () => {
        // Before the first jump there is nothing to see, and no place to tell
        if (!this.#current) {
            return;
        }
        if (this.#placedAt !== null && Math.abs(this.scrollTop - this.#placedAt) < 1) {
            this.#placedAt = null;
            return;
        }
        this.#placedAt = null;
        this.#moving = true;
        clearTimeout(this.#restTimer);
        this.#restTimer = setTimeout(this.#rest, REST);
        this.#frameRequest ??= requestAnimationFrame(() => {
            this.#frameRequest = null;
            this.#follow();
        });
    };

    #follow() {
        // The start of the canvas has come before the start of the book, or after it: this cannot wait
        const start = this.#files[0]?.top ?? 0;
        if (this.scrollTop < Math.max(start, 0) || (this.scrollTop <= 0 && start < -1)) {
            this.#look();
            this.#settle();
        }
        this.#look();
        this.#showSign();
        this.#loadNearby();
        const now = performance.now();
        if (now - this.#toldAt >= TOLD_EVERY) {
            this.#toldAt = now;
            this.#tell('scrolling');
            this.#unloadFar();
        }
    }

    #rest = () => {
        if (this.#fingerDown || this.#scrollbarHeld || this.#turning) {
            this.#restTimer = setTimeout(this.#rest, REST);
            return;
        }
        this.#moving = false;
        this.#look();
        this.#settle();
        this.#showSign();
        this.#untold = !this.#current?.doc;
        this.#tell('scroll');
        this.#unloadFar();
        this.#loadNearby();
    };

    #releaseScrollbar = event => {
        if (event.type === 'pointerup' || event.buttons === 0) {
            this.#scrollbarHeld = false;
        }
    };

    /** Scrolls by a distance, with an animation if the element has the attribute "animated" */
    #turn(distance) {
        this.#turning?.();
        this.#settle();
        const from = this.scrollTop;
        const to = Math.max(0, Math.min(from + distance, this.scrollHeight - this.clientHeight));
        if (!this.hasAttribute('animated') || document.hidden) {
            this.scrollTop = to;
            return Promise.resolve();
        }
        return new Promise(resolve => {
            const started = performance.now();
            let request = null;
            const stop = () => {
                cancelAnimationFrame(request);
                this.#turning = null;
                resolve();
            };
            const step = now => {
                const part = Math.max(0, Math.min((now - started) / TURN_TIME, 1));
                this.scrollTop = from + (to - from) * (1 - (1 - part) ** 2);
                if (part < 1) {
                    request = requestAnimationFrame(step);
                } else {
                    stop();
                }
            };
            // What the reader does with the wheel or a finger wins
            this.#turning = stop;
            request = requestAnimationFrame(step);
        });
    }

    /**
     * Tells the view where the reader is: the first line in the window, as a Range up to the last one of the same file.
     *
     * @param {string} reason as foliate's ("scroll" once a movement is over, "navigation", "anchor"), and "scrolling"
     *     meanwhile
     */
    #tell(reason) {
        const file = this.#current;
        if (!file?.doc) {
            return;
        }
        const { margin } = this.#layout;
        const line = this.scrollTop + READING_LINE - file.top - margin - 1;
        const [lastNode, lastOffset] = lastPlaceOf(file.doc) ?? [file.doc.body, 0];
        const range = file.doc.createRange();
        if (this.#anchor?.file === file && this.#anchor.place) {
            const { startContainer, startOffset } = this.#anchor.place;
            range.setStart(startContainer, startOffset);
        } else {
            range.setStart(...(placeAt(file.doc, line, this.clientHeight / 2) ?? [lastNode, lastOffset]));
        }
        const end = placeAt(file.doc, this.end - margin) ?? [lastNode, isText(lastNode) ? lastOffset + 1 : 0];
        if (range.comparePoint(...end) > 0) {
            range.setEnd(...end);
        }

        const partOf = (one, y) => (one.height > 0 ? Math.max(0, Math.min((y - one.top) / one.height, 1)) : 0);
        const fraction = partOf(file, this.scrollTop);
        // The percentage is the one of the end of the window, which may be in another file
        const bookEnd = this.#files.at(-1).bottom;
        const windowEnd = this.scrollTop + this.clientHeight;
        // The browser rounds the scroll offset: at the end of the book a part of a pixel can be left
        const bottom = windowEnd > bookEnd - 1 ? bookEnd : windowEnd;
        const last = this.#files.findLast(one => one.shown && one.top < bottom) ?? file;
        const bytes = ({ section, inOrder }) => (inOrder && section.size > 0 ? section.size : 0);
        const between = this.#files.slice(file.index, last.index).reduce((sum, one) => sum + bytes(one), 0)
            + partOf(last, bottom) * bytes(last) - fraction * bytes(file);
        const size = bytes(file) > 0 ? Math.max(0, between / bytes(file)) : 0;

        this.#untold = false;
        this.dispatchEvent(new CustomEvent('relocate', { detail: { reason, range, index: file.index, fraction, size } }));
    }
}

if (!customElements.get('book-scroller')) {
    customElements.define('book-scroller', BookScroller);
}
