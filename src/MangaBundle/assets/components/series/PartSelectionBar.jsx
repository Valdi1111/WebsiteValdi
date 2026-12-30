import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import SelectionBar from "@CoreBundle/components/selection/SelectionBar";
import { isMissing } from "@MangaBundle/utils/parts";
import {
    CheckOutlined, CloudDownloadOutlined, DeleteOutlined, EyeInvisibleOutlined, FileZipOutlined, MinusCircleOutlined, PlusCircleOutlined,
    TagOutlined, UndoOutlined,
} from "@ant-design/icons";
import React from "react";

/**
 * The bar of the selected volumes and chapters, with their actions. "Convert" is there only when some can be converted.
 *
 * @param {Object} props
 * @param {import("@CoreBundle/components/selection/useSelection").Selection} props.selection
 * @param {Object[]} props.parts all the ones of the page
 * @param {Object} props.actions see useItemActions
 * @param {?Object} props.admin null for who is not an admin
 * @param {(items: Object[]) => void} props.admin.onKind
 * @param {(items: Object[]) => void} props.admin.onRefresh
 * @param {(items: Object[]) => void} props.admin.onConvert
 * @param {boolean} props.admin.converting
 * @param {() => void} props.reload
 */
export default function PartSelectionBar({ selection, parts, actions, admin, reload }) {
    const isMobile = useIsMobile();
    const { items } = selection;
    const present = items.filter(part => !isMissing(part));
    const convertible = present.filter(part => part.convertible);
    const counted = present.some(part => part.counted);
    const done = () => {
        selection.stop();
        reload();
    };

    const nothing = items.length === 0 ? 'Select a volume or a chapter first' : null;
    const noFile = nothing ?? (present.length === 0 ? 'Not on the disk' : null);

    return <SelectionBar
        label={`${selection.count.toLocaleString()} selected`}
        actions={[
            { key: 'markRead', label: 'Mark as read', icon: <CheckOutlined/>, disabledReason: nothing, onClick: () => actions.mark('parts', items, true, done) },
            { key: 'markUnread', label: 'Mark as unread', icon: <UndoOutlined/>, disabledReason: nothing, onClick: () => actions.mark('parts', items, false, done) },
            ...(admin ? [
                { key: 'kind', label: 'Kind', icon: <TagOutlined/>, disabledReason: nothing, onClick: () => admin.onKind(items) },
                convertible.length > 0 && {
                    key: 'convert',
                    label: `Convert to CBZ (${convertible.length})`,
                    icon: <FileZipOutlined/>,
                    disabledReason: admin.converting ? 'A conversion is running' : null,
                    onClick: () => admin.onConvert(convertible),
                },
                { key: 'refresh', label: 'Refresh', icon: <CloudDownloadOutlined/>, disabledReason: noFile, onClick: () => admin.onRefresh(present) },
                {
                    key: 'count',
                    label: counted || noFile ? 'Leave out of the count' : 'Count again',
                    icon: counted || noFile ? <MinusCircleOutlined/> : <PlusCircleOutlined/>,
                    disabledReason: noFile,
                    onClick: () => actions.count(present, !counted, done),
                },
                { key: 'ignore', label: 'Ignore', icon: <EyeInvisibleOutlined/>, disabledReason: noFile, onClick: () => actions.ignore('parts', present, done) },
                { key: 'delete', label: 'Delete', icon: <DeleteOutlined/>, danger: true, disabledReason: nothing, onClick: () => actions.remove('parts', items, done, reload) },
            ].filter(Boolean) : []),
        ]}
        onSelectAll={() => selection.add(parts.map(part => part.id))}
        allSelected={parts.length > 0 && selection.count === parts.length}
        onClear={selection.clear}
        onCancel={selection.stop}
        compact={isMobile}
        autoFocus={selection.started}
        ariaLabel="Selected volumes and chapters"
    />;
}
