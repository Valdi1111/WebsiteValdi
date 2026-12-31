import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { BOOKS_PER_PAGE } from "@BooksBundle/constants";
import useBookUpdates, { useDebouncedCallback, useNewCovers, withoutThumbnail } from "@BooksBundle/components/live/useBookUpdates";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import React from "react";

/** The largest page GET …/books/all accepts (BookListQuery) */
const MAX_LIMIT = 100;

/**
 * `count` books from `offset`, in requests of at most MAX_LIMIT sent together
 *
 * @returns {Promise<{books: Object[], books_count: number, total_count: number, missing_count: number}>}
 */
function fetchRange(api, query, offset, count) {
    const requests = [];
    for (let start = 0; start < count; start += MAX_LIMIT) {
        requests.push(api.books().getAll({ ...query, offset: offset + start, limit: Math.min(MAX_LIMIT, count - start) }));
    }
    return Promise.all(requests).then(responses => ({
        books: responses.flatMap(res => res.data.books),
        // The last answer is the most recent count
        books_count: responses[responses.length - 1].data.books_count,
        total_count: responses[responses.length - 1].data.total_count,
        missing_count: responses[responses.length - 1].data.missing_count,
    }));
}

/**
 * The "All books" list, loaded page by page from GET …/books/all with the search, filters and sort of `params`.
 *
 * - New params start over from the first page. Until it answers there is nothing more to load, so a "load more"
 *   of the previous params cannot mix their books with the new ones; an answer to older params is ignored. If the
 *   first page fails, the list is emptied: the books of the previous params would look like results.
 * - loadMore() appends the next page; only one request runs at a time. A page that brings back a book already in the
 *   list says that the order changed on the server meanwhile (a book opened on another device goes on top of "Recently
 *   read", and nothing is published for it): the whole list is then loaded again, up to that page. When it fails the list stops loading by
 *   itself (`stalled`) until loadMore() is called again (the "Load more" button), so a server error cannot turn
 *   into a loop of requests.
 * - A book update of Mercure (add, recreate, remove) reloads every page loaded so far, with the current params,
 *   once the updates stop for half a second; more than 100 books are reloaded in several requests. So do the covers it
 *   waits for, once they are made, and a connection to the hub that opens: updates may have been missed before it. They
 *   do nothing until the first page has loaded.
 * - reload() does the same after a change nothing is published for, together with the updates that arrive meanwhile.
 *   While `hold` is true the updates do nothing: an action on many books publishes one for each, and calls reload()
 *   at its end.
 *
 * @param {{q?: string, sort?: string, order?: string, status?: string, shelf?: string}} params with the ones of readFilters().
 *        Empty values are not sent
 * @param {{hold?: boolean}} [options]
 * @returns {{books: Object[], booksCount: number, totalCount: number, missingCount: number, loading: boolean, loadingMore: boolean,
 *            hasMore: boolean, stalled: boolean, loadMore: () => void, reload: () => void,
 *            error: ?{message: string, kind: string}}}
 *          `error.kind` is `reset` (the first page), `more` or `reload`
 */
export default function useBookList(params, { hold = false } = {}) {
    const api = useBackendApi();
    const { libraryId } = useLibrary();
    const [state, setState] = React.useState({ books: [], booksCount: 0, totalCount: 0, missingCount: 0 });
    const [loading, setLoading] = React.useState(true);
    const [loadingMore, setLoadingMore] = React.useState(false);
    const [stalled, setStalled] = React.useState(false);
    const [error, setError] = React.useState(null);
    const [loaded, setLoaded] = React.useState(false);

    // Only the values set, so an empty filter is not sent
    const queryKey = JSON.stringify(Object.entries(params).filter(([, value]) => value !== undefined && value !== null && value !== ''));
    const query = React.useMemo(() => Object.fromEntries(JSON.parse(queryKey)), [queryKey]);

    // Each request gets a number: only the answer to the latest one is used
    const sequence = React.useRef(0);
    // The kind of the request running ('reset', 'more', 'reload'), null when none: read synchronously by loadMore
    const busy = React.useRef(null);
    const latest = React.useRef({ query, books: [] });
    latest.current = { query, books: state.books };

    const load = React.useCallback((kind, offset, count) => {
        const request = ++sequence.current;
        busy.current = kind;
        return fetchRange(api, latest.current.query, offset, count)
            .then(data => {
                if (request !== sequence.current) {
                    return undefined;
                }
                if (offset > 0) {
                    const known = new Set(latest.current.books.map(book => book.id));
                    if (data.books.some(book => known.has(book.id))) {
                        // Not just dropped: the list would stay one book short, and ask for the next page forever
                        return load(kind, 0, offset + count);
                    }
                }
                setState(previous => ({
                    books: offset > 0 ? [...previous.books, ...data.books] : data.books,
                    booksCount: data.books_count,
                    totalCount: data.total_count,
                    missingCount: data.missing_count,
                }));
                setError(null);
                setStalled(false);
                setLoaded(true);
                return undefined;
            }, err => {
                if (request !== sequence.current) {
                    return;
                }
                setError({ message: err.response?.data?.detail ?? err.message ?? 'The request failed.', kind });
                if (kind === 'reset') {
                    setState(previous => ({ ...previous, books: [], booksCount: 0 }));
                } else if (kind === 'more') {
                    setStalled(true);
                }
            })
            .finally(() => {
                if (request === sequence.current) {
                    busy.current = null;
                    setLoading(false);
                    setLoadingMore(false);
                }
            });
    }, [api]);

    React.useEffect(() => {
        setLoading(true);
        setLoadingMore(false);
        setStalled(false);
        load('reset', 0, BOOKS_PER_PAGE);
    }, [load, query]);

    const loadMore = React.useCallback(() => {
        if (busy.current) {
            return;
        }
        setLoadingMore(true);
        load('more', latest.current.books.length, BOOKS_PER_PAGE);
        // state.books: a new function after a reload makes InfiniteList look at the end of the list again. A scroll to it
        // while the reload ran did nothing
    }, [load, state.books]);

    // Every page loaded so far, again (the books may have moved between the pages)
    const reload = useDebouncedCallback(() => {
        load('reload', 0, Math.max(latest.current.books.length, BOOKS_PER_PAGE));
    }, 500);

    const follow = () => loaded && !hold && reload();
    useBookUpdates(book => book.library_id === libraryId, follow);
    useNewCovers(withoutThumbnail(state.books), follow);

    return {
        books: state.books,
        booksCount: state.booksCount,
        totalCount: state.totalCount,
        missingCount: state.missingCount,
        loading,
        loadingMore,
        hasMore: !loading && state.books.length < state.booksCount,
        stalled,
        loadMore,
        reload,
        error,
    };
}
