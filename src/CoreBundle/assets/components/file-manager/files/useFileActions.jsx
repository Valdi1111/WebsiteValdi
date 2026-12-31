import { errorDetail } from "@CoreBundle/api-utils";
import { useRefreshActivities } from "@CoreBundle/components/activity/ActivityProvider";
import { parentId } from "@CoreBundle/components/file-manager/address";
import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import { clipboardAfterPaste, describeRefused } from "@CoreBundle/components/file-manager/files/clipboard";
import { formatCount } from "@CoreBundle/format-utils";
import { FolderFilled } from "@ant-design/icons";
import { Alert, App } from "antd";
import React from "react";

/**
 * @typedef {Object} FileEntry a file or a folder, as the server lists it
 * @property {string} id its path in the file manager
 * @property {string} title its name
 * @property {string} type "folder", or the kind of file
 */

// Deletions running at once: the libraries are on a hard disk, which gets slower with more
const DELETIONS_AT_ONCE = 2;

export const isFolder = entry => entry.type === 'folder';

/**
 * "2 folders and 5 files"
 *
 * @param {FileEntry[]} entries
 * @returns {string}
 */
export function describeEntries(entries) {
    const folders = entries.filter(isFolder).length;
    const files = entries.length - folders;
    return [folders > 0 && formatCount(folders, 'folder'), files > 0 && formatCount(files, 'file')].filter(Boolean).join(' and ');
}

function entryName(entry) {
    return isFolder(entry)
        ? <><FolderFilled style={{ color: '#faad14' }} aria-label="Folder"/> {entry.title}</>
        : entry.title;
}

/**
 * The actions on a list of entries of the file manager: delete, copy, cut and paste. They do not know where the
 * entries come from (the menu of a row, the rows selected in the table), and they work on one entry or on many. `open` and
 * `extract` are for one.
 *
 * - `open` opens a folder, or a file in another tab.
 * - `remove` asks first, then deletes a few at a time with the progress (useBulkAction). `onFinish` tells what is left.
 * - `copy` and `cut` put the files in the clipboard; the folders among the entries are left out, with a message that
 *   names them.
 * - `paste` copies or moves the clipboard into the open folder, with one request. The server moves at once what stays on
 *   the same disk, and its worker does the rest: the panel in the header shows it, and the folder is loaded again when it
 *   ends (FileManager). What the server refuses goes back to the clipboard, to paste it somewhere else.
 * - `extract` asks the worker for the content of a .zip file, which the panel shows too.
 *
 * What is done at once loads the open folder again at its end, and the tree when folders were deleted.
 *
 * @returns {{
 *     open: (entry: FileEntry) => void,
 *     remove: (entries: FileEntry[], onFinish?: (outcome: {done: FileEntry[], left: FileEntry[]}) => void) => void,
 *     copy: (entries: FileEntry[]) => void,
 *     cut: (entries: FileEntry[]) => void,
 *     paste: () => void,
 *     extract: (entry: FileEntry) => void,
 * }} all but paste are stable
 */
export default function useFileActions() {
    const {
        api, selectedFolder, setSelectedFolder, setSelectedFile, reloadFolders, reloadFiles, clipboard, setClipboard, entryChanged, runBulkAction,
    } = useFileManager();
    const refreshActivities = useRefreshActivities();
    const { message } = App.useApp();
    const folderId = selectedFolder?.id ?? null;

    const open = React.useCallback(entry => {
        if (isFolder(entry)) {
            setSelectedFolder(entry);
            return;
        }
        const link = document.createElement('a');
        link.href = api.fmDirectUrl(entry.id);
        link.target = '_blank';
        link.click();
        link.remove();
        api.fmAddRecent(entry.id).catch(() => {});
    }, [api, setSelectedFolder]);

    const remove = React.useCallback((entries, onFinish) => {
        const folders = entries.filter(isFolder);
        const single = entries.length === 1;
        const noun = folders.length === entries.length ? 'folder' : (folders.length === 0 ? 'file' : 'item');

        runBulkAction({
            items: entries,
            atOnce: DELETIONS_AT_ONCE,
            task: entry => isFolder(entry) ? api.fmDeleteFolder(entry.id) : api.fmDeleteFile(entry.id),
            noun,
            past: 'deleted',
            doing: count => `Deleting ${formatCount(count, noun)}`,
            nameOf: entryName,
            confirm: {
                title: single ? `Are you sure you want to delete this ${noun}?` : `Delete ${describeEntries(entries)}?`,
                okText: 'Delete',
                danger: true,
                description: folders.length > 0 && <Alert
                    type="warning"
                    showIcon
                    title={folders.length === 1
                        ? 'The folder is deleted with everything inside it.'
                        : `The ${folders.length} folders are deleted with everything inside them.`}
                />,
            },
            onFinish: outcome => {
                outcome.done.forEach(entry => entryChanged(entry.id));
                if (outcome.done.some(isFolder)) {
                    reloadFolders();
                }
                reloadFiles();
                onFinish?.(outcome);
            },
        });
    }, [api, runBulkAction, entryChanged, reloadFolders, reloadFiles]);

    const putInClipboard = React.useCallback((action, entries) => {
        const files = entries.filter(entry => !isFolder(entry));
        const folders = entries.filter(isFolder);
        if (folders.length > 0) {
            message.warning(`Only files can be copied or moved. Left out: ${folders.map(folder => folder.title).join(', ')}`, 6);
        }
        if (files.length > 0) {
            // The results of a search can be in many folders
            const from = parentId(files[0].id);
            setClipboard({ action, items: files, from: files.every(file => parentId(file.id) === from) ? from : null });
        }
    }, [message, setClipboard]);

    const copy = React.useCallback(entries => putInClipboard('copy', entries), [putInClipboard]);
    const cut = React.useCallback(entries => putInClipboard('cut', entries), [putInClipboard]);

    const paste = React.useCallback(async () => {
        if (!clipboard || folderId === null) {
            return;
        }
        const { action, items } = clipboard;
        // Out of the clipboard at once, so that it is not pasted twice
        setClipboard(null);
        let result;
        try {
            result = (await api.fmPaste(action === 'copy' ? 'copy' : 'move', items.map(({ id }) => id), folderId)).data;
        } catch (error) {
            message.error(errorDetail(error));
            // Not over something copied meanwhile
            setClipboard(newer => newer ?? clipboard);
            return;
        }

        const { moved, refused, queued } = result;
        moved.forEach(({ id, file }) => entryChanged(id, file));
        if (refused.length > 0) {
            message.warning(describeRefused(refused), 6);
            setClipboard(newer => newer ?? clipboardAfterPaste(clipboard, refused));
        }
        if (queued) {
            const count = formatCount(items.length - moved.length - refused.length, 'file');
            message.info(`${action === 'copy' ? 'Copying' : 'Moving'} ${count}: you can close the page`);
            refreshActivities();
        }
        if (moved.length > 0) {
            message.success(`${formatCount(moved.length, 'file')} moved`);
            const shown = await reloadFiles();
            // Another folder may be open by now
            const pasted = items.length === 1 && shown?.find(file => file.id === moved[0].file.id);
            if (pasted) {
                setSelectedFile(pasted);
            }
        }
    }, [api, clipboard, folderId, message, setClipboard, setSelectedFile, entryChanged, reloadFiles, refreshActivities]);

    const extract = React.useCallback(async entry => {
        try {
            await api.fmExtract(entry.id);
        } catch (error) {
            message.error(errorDetail(error));
            return;
        }
        message.info(`Extracting ${entry.title}: you can close the page`);
        refreshActivities();
    }, [api, message, refreshActivities]);

    return { open, remove, copy, cut, paste, extract };
}
