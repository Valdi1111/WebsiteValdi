import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { BOOKS_PER_PAGE } from "@BooksBundle/constants";
import useMercureTopic, { BOOK_ACTIONS, TOPICS, useDebouncedCallback } from "@BooksBundle/components/library/list/useMercureTopic";
import React from "react";

/**
 * The "All books" list, loaded page by page from GET …/books/all with the search, filters and sort of `params`.
 *
 * - New params start over from the first page; an answer to older params is ignored.
 * - loadMore() appends the next page.
 * - A book update of Mercure (add, recreate, remove) reloads every page loaded so far, with the current params,
 *   once the updates stop for half a second.
 *
 * @param {{q?: string, sort?: string, order?: string, status?: string, shelf?: string}} params empty values are not sent
 * @returns {{books: Object[], booksCount: number, totalCount: number, loading: boolean, loadingMore: boolean,
 *            hasMore: boolean, loadMore: () => void, error: ?string}}
 */
export default function useBookList(params) {
    const api = useBackendApi();
    const [state, setState] = React.useState({ books: [], booksCount: 0, totalCount: 0 });
    const [loading, setLoading] = React.useState(true);
    const [loadingMore, setLoadingMore] = React.useState(false);
    const [error, setError] = React.useState(null);
    const [loaded, setLoaded] = React.useState(false);

    // Only the values set, so an empty filter is not sent
    const query = React.useMemo(
        () => Object.fromEntries(Object.entries(params).filter(([, value]) => value !== undefined && value !== null && value !== '')),
        [JSON.stringify(params)]
    );

    // Each request gets a number: only the answer to the latest one is used
    const sequence = React.useRef(0);
    const latest = React.useRef({ query, count: 0 });
    latest.current = { query, count: state.books.length };

    const load = React.useCallback((limit, offset, append) => {
        const request = ++sequence.current;
        return api
            .books()
            .getAll({ ...latest.current.query, limit, offset })
            .then(res => {
                if (request !== sequence.current) {
                    return;
                }
                setState(previous => ({
                    books: append ? [...previous.books, ...res.data.books] : res.data.books,
                    booksCount: res.data.books_count,
                    totalCount: res.data.total_count,
                }));
                setError(null);
                setLoaded(true);
            })
            .catch(err => {
                if (request === sequence.current) {
                    setError(err.response?.data?.detail ?? err.message ?? 'The request failed.');
                }
            })
            .finally(() => {
                if (request === sequence.current) {
                    setLoading(false);
                    setLoadingMore(false);
                }
            });
    }, [api]);

    React.useEffect(() => {
        setLoading(true);
        setLoadingMore(false);
        load(BOOKS_PER_PAGE, 0, false);
    }, [load, query]);

    const loadMore = React.useCallback(() => {
        setLoadingMore(true);
        load(BOOKS_PER_PAGE, latest.current.count, true);
    }, [load]);

    // Every page loaded so far, again (the books may have moved between the pages)
    const reload = useDebouncedCallback(() => {
        load(Math.max(latest.current.count, BOOKS_PER_PAGE), 0, false);
    }, 500);

    useMercureTopic(TOPICS.all, payload => {
        if (BOOK_ACTIONS.includes(payload.action)) {
            reload();
        }
    }, loaded);

    return {
        books: state.books,
        booksCount: state.booksCount,
        totalCount: state.totalCount,
        loading,
        loadingMore,
        hasMore: state.books.length < state.booksCount,
        loadMore,
        error,
    };
}
