import React from "react";
import EntryIcon from "@CoreBundle/components/file-manager/files/EntryIcon";
import FilesGrid from "@CoreBundle/components/file-manager/files/FilesGrid";
import FilesSelectionBar from "@CoreBundle/components/file-manager/files/FilesSelectionBar";
import FilesTableRowDropdown from "@CoreBundle/components/file-manager/files/FilesTableRowDropdown";
import useFileActions from "@CoreBundle/components/file-manager/files/useFileActions";
import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import PlaybackMark from "@CoreBundle/components/file-manager/playback/PlaybackMark";
import scrollToElement from "@CoreBundle/components/file-manager/scrollToElement";
import EntryTags from "@CoreBundle/components/file-manager/tags/EntryTags";
import useSelection from "@CoreBundle/components/selection/useSelection";
import { formatBytes, formatDateFromTimestamp } from "@CoreBundle/format-utils";
import { CheckSquareOutlined, MoreOutlined } from "@ant-design/icons";
import { Button, Flex, Tooltip, theme as antdTheme } from "antd";
import LocalTable from "@CoreBundle/components/standard-table/LocalTable";
import "./FilesTable.css";

/**
 * Comparator that keeps the folders above the files in both directions: LocalTable reverses the result in descending
 * order, so the folders-first part is reversed here beforehand.
 */
const foldersFirst = (compare) => (a, b, order) => {
    const aIsFolder = a.type === "folder";
    if (aIsFolder !== (b.type === "folder")) {
        return aIsFolder === (order === "descend") ? 1 : -1;
    }
    return compare(a, b);
};

/**
 * Table row with its context menu. `record` comes from onRow (the row of the empty table has none). Defined once,
 * outside the table: a component created at every render would remount all the rows each time.
 */
function FileRow({ record, className, ...props }) {
    return (
        <FilesTableRowDropdown row={record}>
            <tr {...props} className={`${className ?? ""} fm-table-tr`} />
        </FilesTableRowDropdown>
    );
}

const TABLE_COMPONENTS = { body: { row: FileRow } };

/**
 * File manager table component powered by LocalTable for client-side sorting,
 * multi-condition filtering, and responsive mobile drawers.
 *
 * The admins can select several rows (FilesSelectionBar holds the actions on them):
 * - on desktop with the checkboxes, or with ctrl+click and shift+click on the rows; a plain click still shows the
 *   preview and selects nothing;
 * - on a phone with "Select", which shows the checkboxes: until the bar is closed a tap selects the row instead of
 *   opening it.
 * The selection stays while the rows are sorted, filtered or loaded again, and ends when another folder is opened.
 *
 * As a grid (FilesGrid) the rows are cards under the header of the table, which still sorts and filters. All the rest is
 * the same: changing the view loses nothing.
 *
 * During a search the table is hidden, not removed: its sorting, filters, selection and position are there afterwards.
 */
function FilesTable() {
    const {
        files,
        filesLoading,
        selectedFolder,
        setSelectedFolder,
        selectedFile,
        setSelectedFile,
        linkedFile,
        setShowPreview,
        clipboard,
        isMobile,
        view,
        reloadFiles,
        readOnly,
    } = useFileManager();
    const { open } = useFileActions();

    const selection = useSelection(files, { scope: selectedFolder.id, ready: !filesLoading });
    const selectable = !readOnly && (!isMobile || selection.selecting);

    // Retrieve active theme tokens (Light or Dark) for row highlighting
    const { token: { controlItemBgActive, controlItemBgActiveHover } } = antdTheme.useToken();

    // The file the address asked for can be far down
    const container = React.useRef(null);
    React.useEffect(() => {
        const row = linkedFile?.id && container.current.querySelector(`[data-row-key="${CSS.escape(linkedFile.id)}"]`);
        if (row) {
            scrollToElement(row);
        }
    }, [linkedFile]);

    const isGrid = view === "grid";
    // The header of the grid fits a phone, where the list scrolls sideways
    const narrow = isGrid && isMobile;

    const columns = React.useMemo(() => [
        {
            title: "Name",
            dataIndex: "title",
            filterType: "text",
            defaultSortOrder: "ascend",
            sortDirections: ["ascend", "descend", "ascend"],
            sorter: foldersFirst((a, b) => (a.title || "").localeCompare(b.title || "", "it")),
            render: (text, row) => (
                <Flex className="fm-name-cell" align="center" gap={10} style={{ minWidth: 0, paddingLeft: 8 }}>
                    <EntryIcon entry={row} />
                    <div style={{ overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>
                        {text}
                    </div>
                    <PlaybackMark entry={row} />
                    <EntryTags entry={row} />
                </Flex>
            ),
            className: "fm-table-title-td",
        },
        {
            title: "Size",
            dataIndex: "size",
            filterType: "number",
            // The size shown is rounded: no "equals"
            filterOperators: ["gt", "lt", "between"],
            filterUnit: { label: "MB", size: 1024 * 1024 },
            width: narrow ? 92 : 130,
            render: (size, row) => (row.type === "folder" ? "-" : formatBytes(size)),
            sortDirections: ["ascend", "descend"],
            sorter: foldersFirst((a, b) => (a.size || 0) - (b.size || 0)),
            className: "fm-table-size-td",
        },
        {
            title: "Date",
            dataIndex: "date",
            filterType: "date",
            width: narrow ? 92 : 170,
            sortDirections: ["ascend", "descend"],
            sorter: foldersFirst((a, b) => (a.date || 0) - (b.date || 0)),
            render: formatDateFromTimestamp,
            className: "fm-table-date-td",
        },
        {
            title: "",
            key: "actions",
            width: 44,
            align: "center",
            fixed: "right", // Pin the action column to the right edge during horizontal scrolling
            render: (_, row) => (
                // Prevent bubbling so clicking the action trigger doesn't toggle row selection
                <div onClick={(e) => e.stopPropagation()}>
                    <FilesTableRowDropdown row={row} trigger={["click"]}>
                        <Button
                            type="text"
                            size="small"
                            icon={<MoreOutlined style={{ fontSize: 18 }} />}
                        />
                    </FilesTableRowDropdown>
                </div>
            ),
        },
    ], [narrow]);

    function onRowClick(record, event, shown) {
        if (selectable && (isMobile || event.ctrlKey || event.metaKey || event.shiftKey)) {
            selection.toggle(record.id, { range: event.shiftKey, shown: shown.map((row) => row.id) });
            return;
        }
        if (isMobile) {
            if (record.type === "folder") {
                // Directly navigate into folder on mobile to avoid double-tap issues
                setSelectedFolder(record);
                return;
            }
            // For files: select and immediately open the preview drawer
            setSelectedFile(record);
            setShowPreview?.(true);
            return;
        }

        // Desktop default: highlight the row and show its preview on single click. A range can start from it
        selection.setAnchor(record.id);
        setSelectedFile(record);
    }

    function onRowDoubleClick(record, event) {
        // Two quick clicks that select
        if (selectable && (isMobile || event.ctrlKey || event.metaKey || event.shiftKey)) {
            return;
        }
        open(record);
    }

    const extraActions = !readOnly && isMobile && (
        <Tooltip title="Select">
            <Button
                icon={<CheckSquareOutlined />}
                type={selection.selecting ? "primary" : "default"}
                disabled={files.length === 0}
                onClick={selection.selecting ? selection.stop : selection.start}
                aria-label="Select files"
                aria-pressed={selection.selecting}
            />
        </Tooltip>
    );

    const rowSelection = {
        selectedRowKeys: [...selection.keys],
        onChange: (keys) => selection.replace(keys),
        onSelect: (record) => selection.setAnchor(record.id),
        columnWidth: 40,
        fixed: true,
        getCheckboxProps: (record) => ({ "aria-label": `Select ${record.title}` }),
        getTitleCheckboxProps: () => ({ "aria-label": "Select every row shown" }),
    };

    return (
        <div
            ref={container}
            style={{
                height: "100%",
                width: "100%",
                minWidth: 0,
                display: "flex",
                flexDirection: "column",
                overflow: "hidden",
                // Dynamic CSS variables bound to the current Ant Design theme
                "--fm-selected-bg": controlItemBgActive,
                "--fm-selected-hover-bg": controlItemBgActiveHover,
            }}
        >
            <LocalTable
                rowKey="id"
                // Its path is in the header of the page
                title={selectedFolder.title}
                columns={columns}
                dataSource={files}
                loading={filesLoading}
                pagination={false}
                fillHeight={true}
                compactHeaderOnMobile={true}
                styles={{
                    cardBodyStyle: { padding: 8 },
                    tableFilterRibbonStyle: { marginBottom: 8 },
                }}
                extraToolbarActions={extraActions}
                sticky={true}
                scroll={{ x: 600 }}
                onReload={reloadFiles}
                rowClassName={(record) => (record.id === selectedFile?.id ? "fm-table-row-selected" : "")}
                rowSelection={selectable ? rowSelection : undefined}
                bottomBar={(shown) => !readOnly && (selection.selecting || clipboard) && <FilesSelectionBar
                    key={selection.selecting ? "selection" : "clipboard"}
                    selection={selection}
                    shown={shown}
                />}
                onRow={(record, rowIndex, shown) => ({
                    record,
                    onClick: (e) => onRowClick(record, e, shown),
                    onDoubleClick: (e) => onRowDoubleClick(record, e),
                })}
                components={TABLE_COMPONENTS}
                renderRows={isGrid ? (rows) => <FilesGrid
                    rows={rows}
                    loading={filesLoading}
                    shownId={selectedFile?.id ?? null}
                    selection={selection}
                    selectable={selectable}
                    onClick={onRowClick}
                    onDoubleClick={onRowDoubleClick}
                /> : undefined}
            />
        </div>
    );
}

export default React.memo(FilesTable);
