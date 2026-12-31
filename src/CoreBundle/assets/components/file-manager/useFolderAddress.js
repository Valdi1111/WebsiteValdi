import { folderAddress, folderFromId, parentId, parseAddress, shareable } from "@CoreBundle/components/file-manager/address";
import React from "react";
import { useHref, useLocation, useNavigate } from "react-router";

/**
 * State of a visit that comes from the page itself, not from a link someone sent: its file is highlighted, and the
 * preview stays open or closed as it is
 */
export const FROM_PAGE = { fromPage: true };

/**
 * The open folder of a file manager, kept in the address of the page (address.js) and nowhere else: opening a folder
 * adds an entry to the history, so the back button, a reload and a copied address all work.
 *
 * A search is in the address too, over the folder it was started from. The whole search is one entry of the history,
 * whatever is typed meanwhile: going back leads to the folder.
 *
 * @param {string} address where the page of the file manager is, without a "/" at its end; its route must also match
 *        everything below ("/files/*")
 * @returns {{
 *     folder: {id: string, key: string, title: string, type: string},
 *     fileName: ?string,
 *     fromPage: boolean,
 *     searching: boolean,
 *     query: ?string,
 *     tags: number[],
 *     inFolder: boolean,
 *     visit: string,
 *     openFolder: (id: string, options?: {replace?: boolean, fileName?: ?string, preview?: boolean}) => void,
 *     dropFile: () => void,
 *     search: (changes: {query?: ?string, tags?: number[], inFolder?: boolean}) => void,
 *     moveSearch: (folderId: string) => void,
 *     closeSearch: () => void,
 *     addressOf: (folder: {id: string}, fileName?: ?string) => {pathname: string, search: string},
 *     linkTo: (entry: {id: string, title: string, type: string}) => string,
 * }} `fileName`: the file the address asks to show, `fromPage`: see FROM_PAGE; `searching`: whether there is a search, of
 *          the text `query` (null without one), of the `tags` (their ids) or of both, and `inFolder` whether only in the
 *          open folder; `visit`: changes at every entry of the history; `search`: starts a search, or changes the one that
 *          there is, which is closed when no text and no tag is left; `openFolder`: with `preview` the file is shown as a link shows it, in the preview; `dropFile`: takes the file
 *          out of the address, in place; `addressOf`: of a folder, for a link of the page; `linkTo`: the absolute
 *          address of a file or a folder, to share. The functions are stable
 */
export default function useFolderAddress(address) {
    const location = useLocation();
    const navigate = useNavigate();
    const { folderId, fileName, query, tags: parsedTags, inFolder } = parseAddress(address, location);
    const folder = React.useMemo(() => folderFromId(folderId), [folderId]);
    const tags = React.useMemo(() => parsedTags, [parsedTags.join()]);
    const searching = query !== null || tags.length > 0;
    // With the base name of the router
    const base = useHref(address);

    const latest = React.useRef(null);
    latest.current = { navigate, address, base, folderId, searching, query, tags, inFolder, visit: location.key, state: location.state };
    // The visit openFolder() or closeSearch() is leaving. The router renders an address a little after it is in the
    // browser's bar: in between, dropFile() would write the old folder over the new one, and a search closed twice (a
    // double click) would go back twice
    const leaving = React.useRef(null);
    React.useEffect(() => {
        leaving.current = null;
    }, [location.key]);

    const openFolder = React.useCallback((id, { replace = false, fileName: file = null, preview = false } = {}) => {
        const { navigate: go, address: page, folderId: open, searching: isSearch, visit } = latest.current;
        if (id !== open || isSearch || file !== null) {
            leaving.current = visit;
            go(folderAddress(page, id, { fileName: file }), { replace, state: preview ? null : FROM_PAGE });
        }
    }, []);

    // Another folder under the same search, when the one it was started from is renamed or deleted. Without its state:
    // the entry before has the old folder, so closing the search must not go back to it
    const moveSearch = React.useCallback(id => {
        const { navigate: go, address: page, query: searched, tags: tagged, inFolder: only } = latest.current;
        go(folderAddress(page, id, { query: searched, tags: tagged, inFolder: only }), { replace: true });
    }, []);

    const closeSearch = React.useCallback(() => {
        const { navigate: go, address: page, folderId: open, searching: isSearch, visit, state } = latest.current;
        if (!isSearch || leaving.current === visit) {
            return;
        }
        leaving.current = visit;
        if (state?.fromFolder) {
            // The entry before is the folder as it was, with the file that was shown
            go(-1);
        } else {
            go(folderAddress(page, open), { replace: true });
        }
    }, []);

    const search = React.useCallback(changes => {
        const { navigate: go, address: page, folderId: open, searching: isSearch, query: searched, tags: tagged, inFolder: only, state } = latest.current;
        const next = { query: searched, tags: tagged, inFolder: only, ...changes };
        if (next.query === null && next.tags.length === 0) {
            closeSearch();
            return;
        }
        go(folderAddress(page, open, next), isSearch ? { replace: true, state } : { state: { fromFolder: true } });
    }, [closeSearch]);

    const dropFile = React.useCallback(() => {
        const { navigate: go, address: page, folderId: open, visit } = latest.current;
        if (leaving.current !== visit) {
            go(folderAddress(page, open), { replace: true });
        }
    }, []);

    const addressOf = React.useCallback((target, file = null) => folderAddress(latest.current.address, target.id, { fileName: file }), []);

    const linkTo = React.useCallback(entry => {
        const isFolder = entry.type === "folder";
        const { pathname, search } = folderAddress(
            latest.current.base,
            isFolder ? entry.id : parentId(entry.id),
            { fileName: isFolder ? null : entry.title },
        );
        return window.location.origin + shareable(pathname + search);
    }, []);

    return {
        folder, fileName, fromPage: Boolean(location.state?.fromPage), searching, query, tags, inFolder, visit: location.key,
        openFolder, dropFile, search, moveSearch, closeSearch, addressOf, linkTo,
    };
}
