import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import FolderPath from "@CoreBundle/components/file-manager/FolderPath";
import RecentFiles from "@CoreBundle/components/file-manager/recent/RecentFiles";
import FileSearchBox from "@CoreBundle/components/file-manager/search/FileSearchBox";
import TagFilter from "@CoreBundle/components/file-manager/tags/TagFilter";
import {
    AppstoreOutlined,
    ArrowLeftOutlined,
    EyeInvisibleOutlined,
    EyeOutlined,
    NodeCollapseOutlined,
    NodeExpandOutlined,
    SearchOutlined,
    UnorderedListOutlined,
} from "@ant-design/icons";
import { Button, Flex, Tooltip } from "antd";
import React from "react";

/**
 * The header of the file manager, one row: the folder tree, where the open folder is, the list or the grid, the recent
 * files, the search with the filter by tag, and the preview.
 *
 * On a phone the search is a button that puts its field and the tags in place of the whole row; the arrow next to the
 * field closes the search and gives the row back.
 */
export default function FileManagerToolbar() {
    const {
        treeDrawerOpen, setTreeDrawerOpen,
        showTree, setShowTree,
        showPreview, setShowPreview,
        view, setView,
        searching, closeSearch,
        isMobile,
    } = useFileManager();
    // The field of the phone, open before anything is typed
    const [fieldOpen, setFieldOpen] = React.useState(false);
    React.useEffect(() => {
        // From here on the search keeps it open, until another folder is opened
        if (searching) {
            setFieldOpen(false);
        }
    }, [searching]);

    // Unified tree collapse/expand toggle: toggles drawer on mobile, collapses Splitter panel on desktop
    const handleToggleTree = () => {
        if (isMobile) {
            setTreeDrawerOpen(prev => !prev);
        } else {
            setShowTree(prev => !prev);
        }
    };

    const isTreeActive = isMobile ? treeDrawerOpen : showTree;
    const treeLabel = isTreeActive ? "Collapse folder tree" : "Expand folder tree";
    const viewLabel = view === "grid" ? "Show as a list" : "Show as a grid";
    const previewLabel = showPreview ? "Hide file preview" : "Show file preview";

    if (isMobile && (fieldOpen || searching)) {
        return (
            <Flex style={{ width: "100%", padding: 8 }} align="center" gap={8}>
                <Button
                    icon={<ArrowLeftOutlined />}
                    onClick={() => {
                        setFieldOpen(false);
                        closeSearch();
                    }}
                    aria-label="Close the search"
                />
                <FileSearchBox
                    autoFocus={fieldOpen}
                    onEmpty={() => setFieldOpen(true)}
                    onEscape={() => setFieldOpen(false)}
                    style={{ flex: 1, minWidth: 0, width: "auto" }}
                />
                <TagFilter />
            </Flex>
        );
    }

    return (
        <Flex style={{ width: "100%", padding: 8 }} align="center" gap={8}>
            {/* The results take the place of the tree on desktop */}
            <Tooltip title={searching ? "The tree is back when the search is closed" : treeLabel}>
                <Button
                    icon={isTreeActive ? <NodeCollapseOutlined /> : <NodeExpandOutlined />}
                    onClick={handleToggleTree}
                    disabled={searching}
                    aria-label={treeLabel}
                />
            </Tooltip>

            <FolderPath />
            <RecentFiles />

            <Tooltip title={viewLabel}>
                <Button
                    icon={view === "grid" ? <UnorderedListOutlined /> : <AppstoreOutlined />}
                    onClick={() => setView(view === "grid" ? "list" : "grid")}
                    aria-label={viewLabel}
                />
            </Tooltip>

            {isMobile ? (
                <Button icon={<SearchOutlined />} onClick={() => setFieldOpen(true)} aria-label="Search files" />
            ) : (
                <>
                    <FileSearchBox style={{ flexShrink: 0 }} />
                    <TagFilter />
                    <Tooltip title={previewLabel}>
                        <Button
                            icon={showPreview ? <EyeOutlined /> : <EyeInvisibleOutlined />}
                            onClick={() => setShowPreview(!showPreview)}
                            aria-label={previewLabel}
                        />
                    </Tooltip>
                </>
            )}
        </Flex>
    );
}
