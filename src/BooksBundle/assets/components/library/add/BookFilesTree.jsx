import { formatFileDateTime, formatFileTime } from "@BooksBundle/components/library/add/bookAddFiles";
import { formatBytes } from "@CoreBundle/format-utils";
import { BookOutlined, CalendarOutlined, FolderOpenOutlined, FolderOutlined } from "@ant-design/icons";
import { Tag, Tree, Typography } from "antd";
import React from "react";
import "./BookFilesTree.css";

const { Text } = Typography;

// Nothing is ever "selected" (highlighted): a click on a title checks a file or expands a folder or day
const NO_KEYS = [];

// The tree lies on the drawer, whose background (colorBgElevated) differs from the tree's own in the dark theme
const TREE_STYLES = { root: { background: "transparent" } };

/**
 * The icon of a node: an open or closed folder, a calendar for a day, a book for a file
 *
 * @param {{data: import("./bookAddFiles").TreeNode, expanded: boolean}} props the props of the tree node
 */
function nodeIcon({ data, expanded }) {
    switch (data?.kind) {
        case "folder":
            return expanded ? <FolderOpenOutlined/> : <FolderOutlined/>;
        case "day":
            return <CalendarOutlined/>;
        default:
            return <BookOutlined/>;
    }
}

/**
 * A folder or a day: its name, the number of files below it and, for a first-level folder, the shelf its files join
 * once registered ("No shelf" when there is none)
 *
 * @param {import("./bookAddFiles").TreeNode} node
 */
function GroupTitle({ node }) {
    const isFolder = node.kind === "folder";
    return (
        <span className="book-add-row">
            <span className="book-add-name book-add-ellipsis" title={isFolder ? node.path : undefined}>
                {isFolder ? node.name : node.label}
            </span>
            <Text type="secondary">({node.count})</Text>
            {isFolder && node.level === 1 && (node.shelf
                ? <Tag color="blue" className="book-add-shelf book-add-ellipsis" title={`Shelf: ${node.shelf.name}`}>
                    Shelf: {node.shelf.name}
                </Tag>
                : <Text type="secondary" className="book-add-details">No shelf</Text>
            )}
        </span>
    );
}

/**
 * A file: its name, then a smaller line with its details. In the "Recent" view the day is the group, so the details
 * are the folder, the time and the size; in the "Folders" view the folder is the parent, so they are the date with
 * the time and the size.
 *
 * @param {import("./bookAddFiles").NewFile} file
 * @param {"folders"|"recent"} mode
 */
function FileTitle({ file, mode }) {
    const details = [];
    if (mode === "recent") {
        details.push(file.folder);
        if (file.modifiedAt !== null) {
            details.push(formatFileTime(file.modifiedAt));
        }
    } else if (file.modifiedAt !== null) {
        details.push(formatFileDateTime(file.modifiedAt));
    }
    if (file.size !== null) {
        details.push(formatBytes(file.size));
    }

    return (
        <span className="book-add-file" title={file.path}>
            <span className="book-add-ellipsis">{file.file}</span>
            {details.length > 0 && (
                <Text type="secondary" className="book-add-details book-add-ellipsis">{details.join(" · ")}</Text>
            )}
        </span>
    );
}

/**
 * The checkable tree of a view of "Add books": folders or days as parents, the files as leaves (bookAddFiles.js
 * builds the data). Virtual, so a thousand files scroll smoothly: it needs its height in pixels.
 *
 * Checking is controlled and conducted by the tree: `checkedKeys` are file keys only, the tree derives the state of
 * the parents, and `onCheck` gets every checked key (parents included). A click on a file title toggles its
 * checkbox; a click on a folder or day title expands or collapses it.
 *
 * @param {"folders"|"recent"} mode which view the tree shows (the details of the files depend on it)
 * @param {import("./bookAddFiles").TreeNode[]} treeData
 * @param {number} height the height of the tree in pixels
 * @param {string[]} expandedKeys the expanded folders or days
 * @param {(keys: string[]) => void} onExpand the new expanded keys
 * @param {string[]} checkedKeys the keys of the checked files of the tree
 * @param {(keys: string[]) => void} onCheck the keys checked after a click, parents included
 * @param {boolean} disabled nothing can be checked, and titles do nothing when clicked: only the arrows still expand
 *        and collapse
 */
export default function BookFilesTree({ mode, treeData, height, expandedKeys, onExpand, checkedKeys, onCheck, disabled = false }) {
    const titleRender = React.useCallback(node => (
        node.kind === "file" ? <FileTitle file={node.file} mode={mode}/> : <GroupTitle node={node}/>
    ), [mode]);

    // Only folders and days are selectable (files toggle their checkbox instead): the click expands or collapses them
    const onSelect = React.useCallback((keys, { node }) => {
        onExpand(expandedKeys.includes(node.key)
            ? expandedKeys.filter(key => key !== node.key)
            : [...expandedKeys, node.key]);
    }, [expandedKeys, onExpand]);

    const onTreeCheck = React.useCallback(keys => {
        // Without checkStrictly the tree gives an array; the object form is only there for safety
        onCheck(Array.isArray(keys) ? keys : keys.checked);
    }, [onCheck]);

    return (
        <Tree
            className="book-add-tree"
            styles={TREE_STYLES}
            checkable
            virtual
            height={height}
            blockNode
            showIcon
            icon={nodeIcon}
            treeData={treeData}
            expandedKeys={expandedKeys}
            onExpand={onExpand}
            checkedKeys={checkedKeys}
            onCheck={onTreeCheck}
            selectedKeys={NO_KEYS}
            onSelect={onSelect}
            titleRender={titleRender}
            disabled={disabled}
        />
    );
}
