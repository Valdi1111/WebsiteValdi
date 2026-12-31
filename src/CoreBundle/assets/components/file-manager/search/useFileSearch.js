import { isSearchable, resultsAfterChange } from "@CoreBundle/components/file-manager/search/searchText";
import { withChangedTags } from "@CoreBundle/components/file-manager/tags/fileTags";
import React from "react";

const NOTHING = { entries: [], total: 0, truncated: false, incomplete: false, missing: 0 };

/**
 * @typedef {Object} FileSearch
 * @property {'short'|'loading'|'done'|'failed'} status `short`: the text is too short, nothing is asked
 * @property {import("@CoreBundle/components/file-manager/files/useFileActions").FileEntry[]} entries the best matches
 *           first; while loading, the ones of the search before
 * @property {number} total how many match, with the ones left out
 * @property {boolean} truncated some are left out, because they are too many
 * @property {boolean} incomplete the server ran out of time before it had looked everywhere
 * @property {number} missing how many entries with the tags are no longer where they were
 * @property {*} error of a search that failed
 * @property {() => void} retry searches again
 * @property {(id: string, changed?: ?Object) => void} entryChanged see resultsAfterChange()
 * @property {(changed: Object[]) => void} tagsChanged see withChangedTags(). An entry stays also without the tags searched
 */

/**
 * The results of the search in the address of a file manager.
 *
 * A new text stops the request of the one before. The last results are kept while a folder is open: going back to them
 * asks nothing, and shows what was renamed or deleted meanwhile.
 *
 * @param {Object} api
 * @param {?string} query null when no text is being searched
 * @param {number[]} tags the ids of the ones being searched
 * @param {string} folderId the folder to search in, with everything below it
 * @returns {FileSearch}
 */
export default function useFileSearch(api, query, tags, folderId) {
    const [attempt, setAttempt] = React.useState(0);
    // `search`: which one it is about
    const [state, setState] = React.useState({ search: null, status: 'loading', error: null, ...NOTHING });
    const searchable = query === null ? tags.length > 0 : isSearchable(query);
    const search = searchable ? `${attempt} ${tags.join()} ${folderId} ${query ?? ''}` : null;

    React.useEffect(() => {
        if (search === null || (state.search === search && state.status === 'done')) {
            return undefined;
        }
        const controller = new AbortController();
        const settle = next => !controller.signal.aborted && setState({ search, error: null, ...NOTHING, ...next });
        setState(previous => ({ ...previous, search, status: 'loading', error: null }));
        api.fmSearch(folderId, query, tags, controller.signal).then(
            res => settle({ status: 'done', ...res.data }),
            error => settle({ status: 'failed', error }),
        );
        return () => controller.abort();
    }, [api, search]);

    const retry = React.useCallback(() => setAttempt(previous => previous + 1), []);
    const entryChanged = React.useCallback((id, changed = null) => setState(previous => {
        const entries = resultsAfterChange(previous.entries, id, changed);
        return entries === previous.entries
            ? previous
            : { ...previous, entries, total: previous.total - (previous.entries.length - entries.length) };
    }), []);

    const tagsChanged = React.useCallback(changed => setState(previous => ({
        ...previous,
        entries: withChangedTags(previous.entries, changed),
    })), []);

    return {
        ...state,
        // Until the effect of a new search has run, the state is still the one of the search before
        status: !searchable ? 'short' : (state.search === search ? state.status : 'loading'),
        retry,
        entryChanged,
        tagsChanged,
    };
}
