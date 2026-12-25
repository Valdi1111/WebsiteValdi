import "@BooksBundle/utils/bookScroller.js";

/**
 * The renderers of foliate's view: its own paginator for the pages, and BookScroller for the continuous scroll.
 *
 * view.open() creates the paginator, puts it in view.renderer and listens to its events; everything else in the view
 * goes through view.renderer. So another renderer works in its place once it has the same listeners: they are private
 * functions of the view, and are taken here as the view adds them.
 */

/** What may load a file. Not scrollToAnchor(), which foliate also calls by itself at the end of these */
const LOADING = ['goTo', 'next', 'prev'];

/**
 * Makes every call to a renderer end. foliate waits for the frame of a file to load, which never happens once the frame
 * is taken out of the page: when another jump replaces it, or another renderer. Whoever asked would wait for good.
 *
 * @param {object} renderer
 * @returns {() => void} ends the calls still in progress
 */
function endEveryCall(renderer) {
    const inProgress = new Set();
    for (const name of LOADING) {
        const method = renderer[name];
        renderer[name] = (...args) => new Promise((resolve, reject) => {
            inProgress.add(resolve);
            const end = settle => value => {
                // With this one done, what the ones before it were waiting for is no longer there
                for (const other of inProgress) {
                    inProgress.delete(other);
                    if (other === resolve) {
                        break;
                    }
                    other();
                }
                settle(value);
            };
            Promise.resolve(method.apply(renderer, args)).then(end(resolve), end(reject));
        });
    }
    return () => {
        inProgress.forEach(resolve => resolve());
        inProgress.clear();
    };
}

/**
 * The same for the renderer of the books with fixed pages, where two calls at once take away the frames of each other,
 * the newer ones too. One waits for the other, and of those that wait only the last is made.
 *
 * @param {object} renderer
 */
function makeOneCallAtATime(renderer) {
    let running = false;
    let waiting = null;
    const run = async call => {
        running = true;
        try {
            return await call();
        } finally {
            running = false;
            const next = waiting;
            waiting = null;
            next?.start();
        }
    };
    for (const name of LOADING) {
        const method = renderer[name];
        renderer[name] = (...args) => {
            const call = () => method.apply(renderer, args);
            if (!running) {
                return run(call);
            }
            waiting?.skip();
            return new Promise((resolve, reject) => {
                waiting = { start: () => run(call).then(resolve, reject), skip: resolve };
            });
        };
    }
}

/**
 * The files of the book for one renderer. foliate counts how many times each is loaded and unloaded, to free its
 * resources; a renderer replaced while it loads something would never give it back. And of two files that foliate's
 * paginator loads at once the slower would be the one shown: here only the last one asked for arrives.
 *
 * @param {object[]} sections of the book
 * @returns {{sections: object[], takeBack: () => void}}
 */
function lend(sections) {
    const lent = new Map();
    let over = false;
    let asked = 0;
    return {
        sections: sections.map(section => ({
            ...section,
            load: async () => {
                asked += 1;
                const order = asked;
                const source = await section.load();
                if (over || order !== asked) {
                    section.unload?.();
                    // Nobody waits for it any more
                    return new Promise(() => {});
                }
                lent.set(section, (lent.get(section) ?? 0) + 1);
                return source;
            },
            unload: () => {
                const times = lent.get(section) ?? 0;
                if (times > 0) {
                    lent.set(section, times - 1);
                    section.unload?.();
                }
            },
        })),
        takeBack: () => {
            over = true;
            lent.forEach((times, section) => {
                for (let i = 0; i < times; i += 1) {
                    section.unload?.();
                }
            });
            lent.clear();
        },
    };
}

export class BookRenderers {
    #view;
    #listeners = [];
    #renderer;
    #endCalls = () => {};
    #takeBack = () => {};
    /** Known once BookScroller meets a file with vertical lines (its event "vertical") */
    hasVerticalLines = false;

    /**
     * @param {object} view the foliate-view, before its book is open
     */
    constructor(view) {
        this.#view = view;
        Object.defineProperty(view, 'renderer', {
            configurable: true,
            get: () => this.#renderer,
            set: renderer => {
                this.#renderer = renderer;
                const add = renderer.addEventListener;
                renderer.addEventListener = (type, listener, options) => {
                    this.#listeners.push([type, listener]);
                    add.call(renderer, type, listener, options);
                };
            },
        });
    }

    /** To be called once the book is open: what is added to view.renderer from here on is only for that renderer */
    opened() {
        delete this.#renderer.addEventListener;
        Object.defineProperty(this.#view, 'renderer', { configurable: true, get: () => this.#renderer });
        if (this.#view.isFixedLayout) {
            // Its sections are already arranged, and it is never replaced
            makeOneCallAtATime(this.#renderer);
            return;
        }
        this.#renderer.sections = this.#lendFiles();
        this.#endCalls = endEveryCall(this.#renderer);
    }

    /** To be called when the book is closed, after the view */
    closed() {
        this.#endCalls();
        this.#takeBack();
    }

    /** Listens to the renderer in use, whichever it is */
    on(type, listener) {
        this.#listeners.push([type, listener]);
        this.#renderer.addEventListener(type, listener);
    }

    /** Whether BookScroller can show this book: vertical lines scroll sideways */
    get canScrollOn() {
        return !this.#view.isFixedLayout && !this.hasVerticalLines;
    }

    /**
     * Puts the renderer for a layout in the view. The new one is empty: the reader has to go to a place. What the old
     * one was doing ends without having been done.
     *
     * @param {boolean} scrolled the continuous scroll, else the pages
     * @returns {boolean} whether it was another one
     */
    use(scrolled) {
        const continuous = scrolled && this.canScrollOn;
        if (this.#view.isFixedLayout || Boolean(this.#renderer.continuous) === continuous) {
            return false;
        }
        const root = this.#renderer.getRootNode();
        this.#drop(this.#renderer);

        const renderer = document.createElement(continuous ? 'book-scroller' : 'foliate-paginator');
        this.#listeners.forEach(([type, listener]) => renderer.addEventListener(type, listener));
        const sections = this.#lendFiles();
        if (continuous) {
            root.append(renderer);
            renderer.open({ sections });
        } else {
            // Not open(), which would prepare the style sheets of the book a second time
            renderer.setAttribute('exportparts', 'head,foot,filter');
            renderer.bookDir = this.#view.book.dir;
            renderer.sections = sections;
            root.append(renderer);
        }
        this.#endCalls = endEveryCall(renderer);
        this.#renderer = renderer;
        return true;
    }

    #lendFiles() {
        const { sections, takeBack } = lend(this.#view.book.sections);
        this.#takeBack = takeBack;
        return sections;
    }

    #drop(renderer) {
        const [shown] = renderer.getContents();
        // foliate's paginator cannot be destroyed before it has shown something, nor while the document of its frame
        // has no body yet
        if (renderer.continuous || (shown && (!shown.doc || shown.doc.body))) {
            renderer.destroy();
        }
        // It still watches its size, which is now none
        renderer.render = () => {};
        renderer.remove();
        this.#endCalls();
        this.#takeBack();
    }
}
