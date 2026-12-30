import { isMissing, isReadable } from "@MangaBundle/utils/parts";
import {
    CheckOutlined, CloudDownloadOutlined, DeleteOutlined, EditOutlined, EyeInvisibleOutlined, FileTextOutlined, FileZipOutlined, LinkOutlined,
    MinusCircleOutlined, PlusCircleOutlined, ReadOutlined, UndoOutlined,
} from "@ant-design/icons";
import React from "react";

/**
 * What the menu of a part can do. The page keeps it stable: the cards and the rows are memoized.
 *
 * @typedef {Object} PartActions
 * @property {(part: Object) => void} read opens the reader
 * @property {(part: Object, read: boolean) => void} mark
 * @property {(part: Object) => void} describe shows the description of a volume
 * @property {?AdminPartActions} admin null for who is not an admin
 *
 * @typedef {Object} AdminPartActions
 * @property {(part: Object) => void} edit
 * @property {(part: Object) => void} refresh
 * @property {(part: Object) => void} convert
 * @property {(part: Object) => void} count takes the part out of the count, or back in
 * @property {(part: Object) => void} ignore
 * @property {(part: Object) => void} relink
 * @property {(part: Object) => void} remove
 * @property {boolean} converting a conversion is waiting or running
 */

/**
 * The entries of the "More actions" menu of a volume or a chapter, in both views
 *
 * @param {Object} part Part
 * @param {PartActions} actions
 * @returns {?Object[]} null when there is nothing to do
 */
export default function partMenu(part, actions) {
    const { admin } = actions;
    const remove = admin && { key: 'delete', label: 'Delete', icon: <DeleteOutlined/>, danger: true, onClick: () => admin.remove(part) };
    if (isMissing(part)) {
        return admin && [
            { key: 'relink', label: 'Relink', icon: <LinkOutlined/>, onClick: () => admin.relink(part) },
            remove,
        ];
    }

    return [
        isReadable(part) && { key: 'read', label: 'Read', icon: <ReadOutlined/>, onClick: () => actions.read(part) },
        part.progress?.finished
            ? { key: 'unread', label: 'Mark as unread', icon: <UndoOutlined/>, onClick: () => actions.mark(part, false) }
            : { key: 'markRead', label: 'Mark as read', icon: <CheckOutlined/>, onClick: () => actions.mark(part, true) },
        part.has_description && { key: 'description', label: 'Description', icon: <FileTextOutlined/>, onClick: () => actions.describe(part) },
        ...(admin ? [
            { type: 'divider' },
            part.convertible && { key: 'convert', label: 'Convert to CBZ', icon: <FileZipOutlined/>, disabled: admin.converting, onClick: () => admin.convert(part) },
            { key: 'edit', label: 'Edit', icon: <EditOutlined/>, onClick: () => admin.edit(part) },
            { key: 'refresh', label: 'Refresh', icon: <CloudDownloadOutlined/>, onClick: () => admin.refresh(part) },
            part.counted
                ? { key: 'count', label: 'Leave out of the count', icon: <MinusCircleOutlined/>, onClick: () => admin.count(part) }
                : { key: 'count', label: 'Count again', icon: <PlusCircleOutlined/>, onClick: () => admin.count(part) },
            { key: 'ignore', label: 'Ignore', icon: <EyeInvisibleOutlined/>, onClick: () => admin.ignore(part) },
            remove,
        ] : []),
    ].filter(Boolean);
}
