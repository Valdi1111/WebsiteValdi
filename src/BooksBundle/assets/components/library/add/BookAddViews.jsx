import BookFilesTree from "@BooksBundle/components/library/add/BookFilesTree";
import {
    buildFolderTree,
    buildRecentTree,
    filterFiles,
    folderKeysTo,
    isFileKey,
    normalizeFolder,
    pathOfFileKey,
    searchTerms,
} from "@BooksBundle/components/library/add/bookAddFiles";
import useElementHeight from "@BooksBundle/components/library/add/useElementHeight";
import { ClockCircleOutlined, FolderOutlined, SearchOutlined } from "@ant-design/icons";
import { Empty, Flex, Input, Segmented, Tag } from "antd";
import React from "react";

const VIEW_OPTIONS = [
    { value: "folders", label: "Folders", icon: <FolderOutlined/> },
    { value: "recent", label: "Recent", icon: <ClockCircleOutlined/> },
];

const noShrink = { flex: "none" };

/**
 * The two views of "Add books" over the same files and the same selection: "Folders" (the folder tree, all
 * collapsed at first) and "Recent" (the files newest first, grouped by day, all expanded), with one search for both
 * and, when the drawer was opened from a folder, a tag restricting them to that folder until it is closed.
 *
 * The selection holds file paths only. A check in a tree changes only the files the tree shows: the selected files
 * hidden by the search or the folder restriction stay selected, and a folder or day checked during a search selects
 * only its files that match it.
 *
 * Rendered in a flex column (the drawer body): the trees take the height left and are measured to stay virtual.
 * The search, the restriction and the expanded nodes start afresh with each mount (the drawer mounts the views at
 * each opening, once the list is loaded).
 *
 * @param {import("./bookAddFiles").NewFile[]} files every unregistered file
 * @param {?string} folder the folder the drawer was opened from, e.g. "/Overlord"; null for the whole library
 * @param {"folders"|"recent"} view
 * @param {(view: "folders"|"recent") => void} onViewChange
 * @param {Set<string>} selected the paths of the selected files
 * @param {(update: (previous: Set<string>) => Set<string>) => void} onSelectedChange a state setter of `selected`
 * @param {boolean} disabled the selection can't be changed (books are being added)
 */
export default function BookAddViews({ files, folder, view, onViewChange, selected, onSelectedChange, disabled = false }) {
    const [search, setSearch] = React.useState("");
    const [restricted, setRestricted] = React.useState(true);
    // "Folders": the expanded folders the user chose, for the restriction and search they were chosen with ("basis");
    // with another basis the defaults apply again
    const [folderExpansion, setFolderExpansion] = React.useState({ basis: null, keys: [] });
    // "Recent": the days the user collapsed (every other day is expanded)
    const [collapsedDays, setCollapsedDays] = React.useState(() => new Set());

    const [containerRef, height] = useElementHeight();

    // Typing stays responsive: the trees follow the search when React has time
    const deferredSearch = React.useDeferredValue(search);
    const terms = React.useMemo(() => searchTerms(deferredSearch), [deferredSearch]);
    const scope = restricted ? normalizeFolder(folder) : null;

    const shown = React.useMemo(() => filterFiles(files, scope, terms), [files, scope, terms]);
    const shownPaths = React.useMemo(() => new Set(shown.map(file => file.path)), [shown]);

    // Only the tree of the current view is built (each runs over up to a thousand files)
    const tree = React.useMemo(
        () => (view === "recent" ? buildRecentTree(shown) : buildFolderTree(shown)),
        [view, shown]
    );

    const basis = `${scope ?? ""}\n${terms.join(" ")}`;
    const expandedKeys = React.useMemo(() => {
        if (view === "recent") {
            return tree.groupKeys.filter(key => !collapsedDays.has(key));
        }
        if (folderExpansion.basis === basis) {
            return folderExpansion.keys;
        }
        // During a search every folder left in the tree holds a match; else only the restriction folder is open
        return terms.length > 0 ? tree.groupKeys : folderKeysTo(scope);
    }, [view, tree, collapsedDays, folderExpansion, basis, terms, scope]);

    const onExpand = React.useCallback(keys => {
        if (view === "recent") {
            // The days hidden by the search keep their state
            const visible = new Set(tree.groupKeys);
            const expanded = new Set(keys);
            setCollapsedDays(previous => {
                const next = new Set([...previous].filter(key => !visible.has(key)));
                tree.groupKeys.forEach(key => {
                    if (!expanded.has(key)) {
                        next.add(key);
                    }
                });
                return next;
            });
        } else {
            setFolderExpansion({ basis, keys });
        }
    }, [view, tree, basis]);

    const checkedKeys = React.useMemo(
        () => shown.filter(file => selected.has(file.path)).map(file => file.key),
        [shown, selected]
    );

    const onCheck = React.useCallback(keys => {
        const checked = keys.filter(isFileKey).map(pathOfFileKey);
        onSelectedChange(previous => {
            // The selected files the tree doesn't show stay selected; the shown ones are what the tree says
            const next = new Set([...previous].filter(path => !shownPaths.has(path)));
            checked.forEach(path => next.add(path));
            return next;
        });
    }, [shownPaths, onSelectedChange]);

    let content;
    if (shown.length === 0) {
        content = <Empty
            image={Empty.PRESENTED_IMAGE_SIMPLE}
            description={terms.length > 0 ? "No file matches the search" : `No new EPUB file in ${scope}`}
        />;
    } else if (height > 0) {
        // A new tree for each view: its own scroll position, and no expand animation across views
        content = <BookFilesTree
            key={view}
            mode={view}
            treeData={tree.treeData}
            height={height}
            expandedKeys={expandedKeys}
            onExpand={onExpand}
            checkedKeys={checkedKeys}
            onCheck={onCheck}
            disabled={disabled}
        />;
    } else {
        // Not measured yet: a virtual tree without a height would render every node
        content = null;
    }

    return <>
        <Flex gap={8} wrap align="center" style={noShrink}>
            <Segmented options={VIEW_OPTIONS} value={view} onChange={onViewChange}/>
            <Input
                allowClear
                prefix={<SearchOutlined/>}
                placeholder="Search"
                aria-label="Search the files"
                value={search}
                onChange={event => setSearch(event.target.value)}
                style={{ flex: "1 1 120px", minWidth: 0 }}
            />
        </Flex>
        {scope !== null && (
            <div style={noShrink}>
                <Tag closable onClose={() => setRestricted(false)} style={{ marginInlineEnd: 0, whiteSpace: "normal" }}>
                    Only in {scope}
                </Tag>
            </div>
        )}
        <div ref={containerRef} style={{ flex: 1, minHeight: 0, overflow: "hidden" }}>
            {content}
        </div>
    </>;
}
