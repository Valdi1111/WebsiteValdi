import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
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
// One file at a time: a disk copies two large files slower than one after the other, and the server looks for a free
// name before it writes, so two files with the same name sent together could end up on the same one
const TRANSFERS_AT_ONCE = 1;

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
 * entries come from (the menu of a row, the rows selected in the table), and they work on one entry or on many.
 *
 * - `remove` asks first, then deletes a few at a time with the progress (useBulkAction). `onFinish` tells what is left.
 * - `copy` and `cut` put the files in the clipboard; the folders among the entries are left out, with a message that
 *   names them.
 * - `paste` copies or moves the clipboard into the open folder. What fails goes back to the clipboard, to paste it
 *   somewhere else or try again. A single file is pasted in the background, with a toast: copying a large one takes
 *   minutes. Several show the progress dialog, which can stop between one file and the next.
 *
 * Every action loads the open folder again once, at its end, and the tree when folders were deleted.
 *
 * @returns {{
 *     remove: (entries: FileEntry[], onFinish?: (outcome: {done: FileEntry[], left: FileEntry[]}) => void) => void,
 *     copy: (entries: FileEntry[]) => void,
 *     cut: (entries: FileEntry[]) => void,
 *     paste: () => void,
 * }} remove, copy and cut are stable
 */
export default function useFileActions() {
    const {
        api, selectedFolder, setSelectedFile, reloadFolders, reloadFiles, clipboard, setClipboard, updateClipboard, runBulkAction,
    } = useFileManager();
    const { message } = App.useApp();
    const folderId = selectedFolder?.id ?? null;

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
                const deleted = new Set(outcome.done.map(entry => entry.id));
                setSelectedFile(file => (deleted.has(file?.id) ? null : file));
                deleted.forEach(id => updateClipboard(id));
                if (outcome.done.some(isFolder)) {
                    reloadFolders();
                }
                reloadFiles();
                onFinish?.(outcome);
            },
        });
    }, [api, runBulkAction, setSelectedFile, updateClipboard, reloadFolders, reloadFiles]);

    const putInClipboard = React.useCallback((action, entries) => {
        const files = entries.filter(entry => !isFolder(entry));
        const folders = entries.filter(isFolder);
        if (folders.length > 0) {
            message.warning(`Only files can be copied or moved. Left out: ${folders.map(folder => folder.title).join(', ')}`, 6);
        }
        if (files.length > 0) {
            setClipboard({ action, items: files, from: folderId });
        }
    }, [message, setClipboard, folderId]);

    const copy = React.useCallback(entries => putInClipboard('copy', entries), [putInClipboard]);
    const cut = React.useCallback(entries => putInClipboard('cut', entries), [putInClipboard]);

    const paste = React.useCallback(() => {
        if (!clipboard || folderId === null) {
            return;
        }
        const { action, items } = clipboard;
        const copying = action === 'copy';
        const transfer = client => entry => copying ? client.fmCopy(entry.id, folderId) : client.fmMove(entry.id, folderId);

        if (items.length === 1) {
            // Out of the clipboard at once, so that it is not pasted twice while a large file is being copied
            setClipboard(null);
            transfer(api.withLoadingMessage({
                key: 'file-paste-loader',
                loadingContent: copying ? 'Copying file...' : 'Moving file...',
                successContent: `File ${copying ? 'copied' : 'moved'} successfully`,
            }))(items[0]).then(
                res => reloadFiles().then(shown => {
                    // Another folder may be open by now
                    const pasted = shown?.find(file => file.id === res.data.id);
                    if (pasted) {
                        setSelectedFile(pasted);
                    }
                }),
                // The toast says why; not over something copied meanwhile
                () => setClipboard(newer => newer ?? clipboard),
            );
            return;
        }

        runBulkAction({
            items,
            atOnce: TRANSFERS_AT_ONCE,
            task: transfer(api),
            noun: 'file',
            past: copying ? 'copied' : 'moved',
            doing: count => `${copying ? 'Copying' : 'Moving'} ${formatCount(count, 'file')} to ${selectedFolder.title}`,
            nameOf: entryName,
            onFinish: ({ left }) => {
                setClipboard(left.length > 0 ? { ...clipboard, items: left } : null);
                reloadFiles();
            },
        });
    }, [api, clipboard, folderId, selectedFolder?.title, setClipboard, setSelectedFile, reloadFiles, runBulkAction]);

    return { remove, copy, cut, paste };
}
