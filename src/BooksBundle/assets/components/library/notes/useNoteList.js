import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { errorDetail } from "@CoreBundle/api-utils";
import React from "react";

const NOTES_PER_PAGE = 50;

const EMPTY = { groups: [], notesCount: 0, totalCount: 0, offset: 0 };

/**
 * The groups of the next page after the ones shown: the first can go on with the last book
 */
function appendGroups(shown, next) {
    const last = shown[shown.length - 1];
    if (!last || last.book.id !== next[0]?.book.id) {
        return [...shown, ...next];
    }
    return [...shown.slice(0, -1), { ...last, notes: [...last.notes, ...next[0].notes] }, ...next.slice(1)];
}

/**
 * The notes of the user in the library, grouped by book, loaded page by page from GET …/notes with a search and a
 * colour. Another search starts over from the first page, and an answer to an older one is ignored. After a page that
 * failed the list stops loading by itself (`stalled`) until loadMore() is called again.
 *
 * @param {string} q
 * @param {string} color empty for every colour
 * @returns {{groups: {book: Object, notes: Object[]}[], notesCount: number, totalCount: number, offset: number,
 *            loading: boolean, loadingMore: boolean, hasMore: boolean, stalled: boolean, loadMore: () => void,
 *            error: ?string}} `offset`: how many notes have been asked for
 */
export default function useNoteList(q, color) {
    const api = useBackendApi();
    const [state, setState] = React.useState(EMPTY);
    // 'reset' (the first page) or 'more' while a request runs
    const [busy, setBusy] = React.useState('reset');
    const [error, setError] = React.useState(null);

    // Each request gets a number: only the answer to the latest one is used
    const sequence = React.useRef(0);

    const load = React.useCallback(offset => {
        const request = ++sequence.current;
        setBusy(offset > 0 ? 'more' : 'reset');
        setError(null);
        api.notes().get({ q: q || undefined, color: color || undefined, offset, limit: NOTES_PER_PAGE }).then(res => {
            if (request !== sequence.current) {
                return;
            }
            setState(previous => ({
                groups: offset > 0 ? appendGroups(previous.groups, res.data.groups) : res.data.groups,
                notesCount: res.data.notes_count,
                totalCount: res.data.total_count,
                offset: offset + NOTES_PER_PAGE,
            }));
            setBusy(null);
        }, err => {
            if (request !== sequence.current) {
                return;
            }
            if (offset === 0) {
                // The notes of the search before would look like results
                setState(EMPTY);
            }
            setError(errorDetail(err));
            setBusy(null);
        });
    }, [api, q, color]);

    React.useEffect(() => {
        load(0);
        return () => {
            sequence.current += 1;
        };
    }, [load]);

    return {
        ...state,
        loading: busy === 'reset',
        loadingMore: busy === 'more',
        hasMore: busy !== 'reset' && state.offset < state.notesCount,
        stalled: error !== null,
        loadMore: () => busy || load(state.offset),
        error,
    };
}
