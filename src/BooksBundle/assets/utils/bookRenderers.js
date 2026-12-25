import "@BooksBundle/utils/bookScroller.js";

/**
 * The renderers of foliate's view: its own paginator for the pages, and BookScroller for the continuous scroll.
 *
 * view.open() creates the paginator, puts it in view.renderer and listens to its events; everything else in the view
 * goes through view.renderer. So another renderer works in its place once it has the same listeners: they are private
 * functions of the view, and are taken here as the view adds them.
 */

export class BookRenderers {
    #view;
    #listeners = [];
    #renderer;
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
     * Puts the renderer for a layout in the view. The new one is empty: the reader has to go to a place.
     *
     * @param {boolean} scrolled the continuous scroll, else the pages
     * @returns {boolean} whether it was another one
     */
    use(scrolled) {
        const continuous = scrolled && this.canScrollOn;
        if (this.#view.isFixedLayout || Boolean(this.#renderer.continuous) === continuous) {
            return false;
        }
        const old = this.#renderer;
        const root = old.getRootNode();
        // The paginator cannot be destroyed before it has shown something
        if (old.continuous || old.getContents().length > 0) {
            old.destroy();
        }
        old.remove();

        const { book } = this.#view;
        const renderer = document.createElement(continuous ? 'book-scroller' : 'foliate-paginator');
        this.#listeners.forEach(([type, listener]) => renderer.addEventListener(type, listener));
        if (continuous) {
            root.append(renderer);
            renderer.open(book);
        } else {
            // Not open(), which would prepare the style sheets of the book a second time
            renderer.setAttribute('exportparts', 'head,foot,filter');
            renderer.bookDir = book.dir;
            renderer.sections = book.sections;
            root.append(renderer);
        }
        this.#renderer = renderer;
        return true;
    }
}
