import "@BooksBundle/utils/bookScroller.js";

/**
 * The renderers of foliate's view: its own paginator for the pages, and BookScroller for the continuous scroll.
 *
 * view.open() creates the paginator, puts it in view.renderer and listens to its events; everything else in the view
 * goes through view.renderer. So another renderer works in its place once it has the same listeners: they are private
 * functions of the view, and are taken here as the view adds them.
 */

/**
 * Makes a renderer do one thing at a time. Asked for two, foliate's take away the frames of each other while they load,
 * and a frame out of the page never says that it has loaded: whoever asked waits for good, and the place shown is the
 * one that happened to load last. So:
 *
 * - a jump takes the place of the one in progress, which ends there: the last one asked for is the one made;
 * - a jump waits for the page turn in progress, during which foliate would ignore it;
 * - a page turn during a jump is not made: the page it was for is going away.
 *
 * Everything then ends by itself, but for the jump replaced and for what a renderer was doing when it was dropped.
 *
 * @param {object} renderer
 * @param {object} [options]
 * @param {?() => void} [options.abandon] makes the renderer forget the jump in progress; without it a jump waits for
 *     the one in progress, too
 * @param {() => void} [options.atRest] called when a call has ended and no other is in progress
 * @returns {() => void} ends what is in progress, for a renderer that is being dropped
 */
function oneAtATime(renderer, { abandon = null, atRest = () => {} } = {}) {
    const { goTo, next, prev } = renderer;
    /** The call in progress: {isJump, end} */
    let current = null;
    /** The jump that waits: {start, skip} */
    let waiting = null;

    const run = (isJump, method, args) => new Promise((resolve, reject) => {
        const call = { isJump, end: resolve };
        current = call;
        Promise.resolve(method.apply(renderer, args)).then(resolve, reject).finally(() => {
            if (current !== call) {
                return;
            }
            current = null;
            const jump = waiting;
            waiting = null;
            if (jump) {
                jump.start();
            } else {
                atRest();
            }
        });
    });

    renderer.goTo = (...args) => {
        if (current?.isJump && abandon) {
            current.end();
            abandon();
        } else if (current) {
            waiting?.skip();
            return new Promise((resolve, reject) => {
                waiting = { start: () => run(true, goTo, args).then(resolve, reject), skip: resolve };
            });
        }
        return run(true, goTo, args);
    };
    renderer.next = (...args) => (current ? Promise.resolve() : run(false, next, args));
    renderer.prev = (...args) => (current ? Promise.resolve() : run(false, prev, args));

    return () => {
        current?.end();
        waiting?.skip();
        waiting = null;
    };
}

/**
 * The files of the book for one renderer. foliate counts how many times each is loaded and unloaded, to free its
 * resources: a file that arrives when nobody waits for it any more, or that a dropped renderer still has, is given back.
 *
 * @param {object[]} sections of the book
 * @param {(loading: boolean) => void} [onLoading] when a file is asked for, and when it cannot be loaded
 * @returns {{sections: object[], abandon: () => void, takeBack: () => void}} abandon: the file being loaded is no
 *     longer wanted
 */
function lend(sections, onLoading = () => {}) {
    const lent = new Map();
    let over = false;
    let asked = 0;
    return {
        sections: sections.map(section => ({
            ...section,
            load: async () => {
                asked += 1;
                const order = asked;
                onLoading(true);
                let source;
                try {
                    source = await section.load();
                } catch (e) {
                    onLoading(false);
                    throw e;
                }
                if (over || order !== asked) {
                    section.unload?.();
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
        abandon: () => {
            asked += 1;
        },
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
            // Its files are already arranged in pairs, and it is never dropped for another one
            this.#endCalls = oneAtATime(this.#renderer);
        } else {
            this.#preparePaginator(this.#renderer);
        }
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
        root.append(renderer);
        if (continuous) {
            const { sections, takeBack } = lend(this.#view.book.sections);
            this.#takeBack = takeBack;
            renderer.open({ sections });
            // It forgets by itself the jump that another one follows
            this.#endCalls = oneAtATime(renderer, { abandon: () => {} });
        } else {
            // Not open(), which would prepare the style sheets of the book a second time
            renderer.setAttribute('exportparts', 'head,foot,filter');
            renderer.bookDir = this.#view.book.dir;
            this.#preparePaginator(renderer);
        }
        this.#renderer = renderer;
        return true;
    }

    #preparePaginator(renderer) {
        // foliate follows the fingers by itself, and a swipe into another file while one loads would be a second thing
        // at a time: until the page is there, the fingers find only what is behind it
        const setLoading = loading => {
            renderer.style.pointerEvents = loading ? 'none' : '';
        };
        const { sections, abandon, takeBack } = lend(this.#view.book.sections, setLoading);
        renderer.sections = sections;
        renderer.addEventListener('relocate', () => setLoading(false));
        this.#takeBack = takeBack;
        this.#endCalls = oneAtATime(renderer, { abandon, atRest: () => setLoading(false) });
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
