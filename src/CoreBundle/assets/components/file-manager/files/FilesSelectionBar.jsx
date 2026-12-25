import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import useFileActions, { isFolder } from "@CoreBundle/components/file-manager/files/useFileActions";
import SelectionBar from "@CoreBundle/components/selection/SelectionBar";
import { formatCount } from "@CoreBundle/format-utils";
import { CopyOutlined, DeleteOutlined, ScissorOutlined, SnippetsOutlined } from "@ant-design/icons";
import React from "react";

/**
 * The bar under the files table (admins only): the actions on the selected rows, or else, while files were copied or
 * cut, "Paste here" for the open folder. A folder that holds only folders has no row with "Paste" in its menu, and a
 * phone has no right click: this is the way that always works.
 *
 * @param {import("@CoreBundle/components/selection/useSelection").Selection} selection
 * @param {import("@CoreBundle/components/file-manager/files/useFileActions").FileEntry[]} shown the rows shown,
 *        without the ones a filter hides
 */
export default function FilesSelectionBar({ selection, shown }) {
    const { clipboard, setClipboard, selectedFolder, filesLoading, isMobile } = useFileManager();
    const { remove, copy, cut, paste } = useFileActions();

    if (selection.selecting) {
        const { items, count } = selection;
        const shownKeys = shown.map(entry => entry.id);
        const hidden = filesLoading ? 0 : count - shownKeys.filter(key => selection.keys.has(key)).length;
        const nothing = count === 0 ? 'Select something first' : null;
        const noFile = nothing ?? (items.every(isFolder) ? 'Folders cannot be copied or moved, only files' : null);
        const toClipboard = put => () => {
            put(items);
            // The bar becomes "Paste here"
            selection.stop();
        };

        return <SelectionBar
            label={`${count.toLocaleString()} selected`}
            note={hidden > 0 && `${hidden.toLocaleString()} hidden by the filters`}
            actions={[
                { key: 'copy', label: 'Copy', icon: <CopyOutlined/>, onClick: toClipboard(copy), disabledReason: noFile },
                { key: 'cut', label: 'Cut', icon: <ScissorOutlined/>, onClick: toClipboard(cut), disabledReason: noFile },
                {
                    key: 'delete',
                    label: 'Delete',
                    icon: <DeleteOutlined/>,
                    danger: true,
                    onClick: () => remove(items, ({ done }) => selection.finish(done.map(entry => entry.id))),
                    disabledReason: nothing,
                },
            ]}
            onSelectAll={() => selection.add(shownKeys)}
            allSelected={shownKeys.length > 0 && shownKeys.every(key => selection.keys.has(key))}
            onClear={selection.clear}
            onCancel={selection.stop}
            compact={isMobile}
            disabled={filesLoading}
            autoFocus={selection.started}
            ariaLabel="Selected files"
        />;
    }

    if (!clipboard) {
        return null;
    }
    const { action, items, from } = clipboard;
    return <SelectionBar
        label={`${formatCount(items.length, 'file')} to ${action === 'copy' ? 'copy' : 'move'}`}
        note={items.map(file => file.title).join(', ')}
        actions={[{
            key: 'paste',
            label: 'Paste here',
            icon: <SnippetsOutlined/>,
            primary: true,
            onClick: paste,
            disabledReason: action === 'cut' && from === selectedFolder?.id ? 'Open the folder to move them to' : null,
        }]}
        onCancel={() => setClipboard(null)}
        cancelLabel="Do not paste them"
        cancelOnEscape={false}
        compact
        ariaLabel="Files to paste"
    />;
}
