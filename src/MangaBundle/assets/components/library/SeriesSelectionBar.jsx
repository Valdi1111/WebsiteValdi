import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import SelectionBar from "@CoreBundle/components/selection/SelectionBar";
import useIsMangaAdmin from "@MangaBundle/components/useIsMangaAdmin";
import { isMissing } from "@MangaBundle/utils/parts";
import { CheckOutlined, CloudDownloadOutlined, ColumnHeightOutlined, DeleteOutlined, EyeInvisibleOutlined, UndoOutlined } from "@ant-design/icons";
import React from "react";

/**
 * The bar of the selected series, with their actions
 *
 * @param {Object} props
 * @param {import("@CoreBundle/components/selection/useSelection").Selection} props.selection
 * @param {Object} props.list see useSeriesList: "Select all" selects the series loaded so far
 * @param {Object} props.actions see useItemActions
 * @param {(items: Object[]) => void} props.onReadingMode
 * @param {(items: Object[]) => void} props.onRefresh
 * @param {() => void} props.reload
 */
export default function SeriesSelectionBar({ selection, list, actions, onReadingMode, onRefresh, reload }) {
    const isMobile = useIsMobile();
    const isAdmin = useIsMangaAdmin();
    const { items } = selection;
    const present = items.filter(series => !isMissing(series));
    const done = () => {
        selection.stop();
        reload();
    };

    const nothing = items.length === 0 ? 'Select a series first' : null;
    const noFolder = nothing ?? (present.length === 0 ? 'Not on the disk' : null);
    const loaded = list.series.length;

    return <SelectionBar
        label={`${selection.count.toLocaleString()} selected`}
        note={list.hasMore && `${loaded.toLocaleString()} loaded of ${list.seriesCount.toLocaleString()}`}
        actions={[
            { key: 'markRead', label: 'Mark as read', icon: <CheckOutlined/>, disabledReason: nothing, onClick: () => actions.mark('series', items, true, done) },
            { key: 'markUnread', label: 'Mark as unread', icon: <UndoOutlined/>, disabledReason: nothing, onClick: () => actions.mark('series', items, false, done) },
            ...(isAdmin ? [
                { key: 'mode', label: 'Reading mode', icon: <ColumnHeightOutlined/>, disabledReason: nothing, onClick: () => onReadingMode(items) },
                { key: 'refresh', label: 'Refresh metadata', icon: <CloudDownloadOutlined/>, disabledReason: noFolder, onClick: () => onRefresh(present) },
                { key: 'ignore', label: 'Ignore', icon: <EyeInvisibleOutlined/>, disabledReason: noFolder, onClick: () => actions.ignore('series', present, done) },
                { key: 'delete', label: 'Delete', icon: <DeleteOutlined/>, danger: true, disabledReason: nothing, onClick: () => actions.remove('series', items, done, reload) },
            ] : []),
        ]}
        onSelectAll={() => selection.add(list.series.map(series => series.id))}
        selectAllLabel={list.hasMore && !isMobile ? 'Select all the loaded ones' : 'Select all'}
        allSelected={loaded > 0 && list.series.every(series => selection.keys.has(series.id))}
        onClear={selection.clear}
        onCancel={selection.stop}
        compact={isMobile}
        autoFocus={selection.started}
        ariaLabel="Selected series"
    />;
}
