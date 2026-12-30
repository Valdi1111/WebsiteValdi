import { isWithin } from "../address.js";

/** Files that a message names, before "and 2 more" */
const REFUSED_SHOWN = 3;

/**
 * The files waiting to be pasted. Never folders: the server copies and moves files only.
 *
 * @typedef {Object} FileClipboard
 * @property {'copy'|'cut'} action
 * @property {import("@CoreBundle/components/file-manager/files/useFileActions").FileEntry[]} items
 * @property {?string} from the folder they are all in, null when they are in several
 */

/**
 * The clipboard after an entry was deleted or renamed: it holds paths, and one that leads nowhere could never be
 * pasted. The deleted files leave it; the renamed ones stay, with their new path. Deleting or renaming a folder counts
 * for every file inside it.
 *
 * @param {?FileClipboard} clipboard
 * @param {string} id the entry's, before the change; the one of a folder ends with "/"
 * @param {?{id: string}} [renamed] the entry as it is now, null when it was deleted
 * @returns {?FileClipboard} the same object when nothing in it changed, null when nothing is left
 */
export function clipboardAfterChange(clipboard, id, renamed = null) {
    const isFolder = id.endsWith("/");
    const isChanged = path => isWithin(path, id);
    if (!clipboard?.items.some(item => isChanged(item.id))) {
        return clipboard;
    }

    const moved = path => renamed.id + path.slice(id.length);
    const items = clipboard.items.flatMap(item => {
        if (!isChanged(item.id)) {
            return [item];
        }
        if (!renamed) {
            return [];
        }
        return [isFolder ? { ...item, id: moved(item.id), key: moved(item.key) } : renamed];
    });
    if (items.length === 0) {
        return null;
    }
    // The open folder may be the renamed one, or be inside it
    const from = renamed && isFolder && clipboard.from && isChanged(clipboard.from) ? moved(clipboard.from) : clipboard.from;
    return { ...clipboard, items, from };
}

/**
 * The clipboard after a paste: only what the server refused, to paste it somewhere else
 *
 * @param {FileClipboard} clipboard
 * @param {{id: string, reason: string}[]} refused
 * @returns {?FileClipboard} null when nothing was refused
 */
export function clipboardAfterPaste(clipboard, refused) {
    const items = clipboard.items.filter(item => refused.some(({ id }) => id === item.id));
    return items.length === 0 ? null : { ...clipboard, items };
}

/**
 * @param {{id: string, reason: string}[]} refused
 * @returns {string} "film.mkv: A file with this name already exists in destination!"
 */
export function describeRefused(refused) {
    const lines = refused.slice(0, REFUSED_SHOWN).map(({ id, reason }) => `${id.split("/").at(-1)}: ${reason}`);
    return [...lines, refused.length > REFUSED_SHOWN && `and ${refused.length - REFUSED_SHOWN} more`].filter(Boolean).join(" ");
}
