import { folderAddress, folderFromId, parentId, parseAddress, shareable } from "@CoreBundle/components/file-manager/address";
import React from "react";
import { useHref, useLocation, useNavigate } from "react-router";

/**
 * The open folder of a file manager, kept in the address of the page (address.js) and nowhere else: opening a folder
 * adds an entry to the history, so the back button, a reload and a copied address all work.
 *
 * @param {string} address where the page of the file manager is, without a "/" at its end; its route must also match
 *        everything below ("/files/*")
 * @returns {{
 *     folder: {id: string, key: string, title: string, type: string},
 *     fileName: ?string,
 *     visit: string,
 *     openFolder: (id: string, options?: {replace?: boolean}) => void,
 *     dropFile: () => void,
 *     linkTo: (entry: {id: string, title: string, type: string}) => string,
 * }} `fileName`: the file the address asks to show; `visit`: changes at every entry of the history; `dropFile`: takes
 *          the file out of the address, in place; `linkTo`: the absolute address of a file or a folder. The functions
 *          are stable
 */
export default function useFolderAddress(address) {
    const location = useLocation();
    const navigate = useNavigate();
    const { folderId, fileName } = parseAddress(address, location);
    const folder = React.useMemo(() => folderFromId(folderId), [folderId]);
    // With the base name of the router
    const base = useHref(address);

    const latest = React.useRef(null);
    latest.current = { navigate, address, base, folderId, visit: location.key };
    // The visit openFolder() is leaving. The router renders an address a little after it is in the browser's bar:
    // dropFile() in between would write the old folder over the new one
    const leaving = React.useRef(null);
    React.useEffect(() => {
        leaving.current = null;
    }, [location.key]);

    const openFolder = React.useCallback((id, { replace = false } = {}) => {
        const { navigate: go, address: page, folderId: open, visit } = latest.current;
        if (id !== open) {
            leaving.current = visit;
            go(folderAddress(page, id), { replace });
        }
    }, []);

    const dropFile = React.useCallback(() => {
        const { navigate: go, address: page, folderId: open, visit } = latest.current;
        if (leaving.current !== visit) {
            go(folderAddress(page, open), { replace: true });
        }
    }, []);

    const linkTo = React.useCallback(entry => {
        const isFolder = entry.type === "folder";
        const { pathname, search } = folderAddress(
            latest.current.base,
            isFolder ? entry.id : parentId(entry.id),
            isFolder ? null : entry.title,
        );
        return window.location.origin + shareable(pathname + search);
    }, []);

    return { folder, fileName, visit: location.key, openFolder, dropFile, linkTo };
}
