import FileManagerContext from "@CoreBundle/components/file-manager/FileManagerContext";
import createFileManagerApi from "@CoreBundle/components/file-manager/FileManagerApi";
import FilePreview from "@CoreBundle/components/file-manager/preview/FilePreview";
import FoldersTree from "@CoreBundle/components/file-manager/folders/FoldersTree";
import { clipboardAfterChange } from "@CoreBundle/components/file-manager/files/clipboard";
import FilesTable from "@CoreBundle/components/file-manager/files/FilesTable";
import FileManagerToolbar from "@CoreBundle/components/file-manager/FileManagerToolbar";
import useBulkAction from "@CoreBundle/components/selection/useBulkAction";
import { Layout, Splitter, Drawer, Grid, App } from "antd";
import React from "react";
import "./FileManager.css";

const { useBreakpoint } = Grid;

// Side panels of the desktop splitter, shown or hidden (size 0). A hidden panel has no padding, or it would keep a width
const PANEL_STYLE = { height: '100%', overflow: 'hidden', paddingLeft: 8, paddingRight: 8 };
const HIDDEN_PANEL_STYLE = { height: '100%', overflow: 'hidden' };

/**
 * Root File Manager component.
 * Manages global file system states, collapsible desktop panels, and responsive mobile drawers.
 */
export default function FileManager({ apiUrl, readOnly = false }) {
    const [info, setInfo] = React.useState(null);
    const [showPreview, setShowPreview] = React.useState(false);
    const [selectedFolder, setSelectedFolder] = React.useState(null);
    const [selectedFile, setSelectedFile] = React.useState(null);
    const [clipboard, setClipboard] = React.useState(null);
    const [treeDrawerOpen, setTreeDrawerOpen] = React.useState(false);
    const [showTree, setShowTree] = React.useState(true); // Controls desktop directory tree collapse state
    // Widths of the side panels of the desktop splitter, kept while they are hidden. Always percentages: antd limits the
    // sizes only while dragging, so with px widths a narrower window would leave no room for the files table
    const [treeSize, setTreeSize] = React.useState("20%");
    const [previewSize, setPreviewSize] = React.useState("25%");

    const [folders, setFolders] = React.useState([{
        id: "/",
        key: "/",
        title: "Root",
        children: [],
        isLeaf: false,
    }]);
    const [files, setFiles] = React.useState([]);
    const [filesLoading, setFilesLoading] = React.useState(false);

    const screens = useBreakpoint();
    // Screen widths below md (768px) are treated as mobile devices
    const isMobile = !screens.md;

    // The dialog of the actions on several files is here, above the rows and menus that start them
    const { run: runBulkAction, dialog: bulkActionDialog } = useBulkAction();

    const app = App.useApp();
    const api = React.useMemo(() => createFileManagerApi(apiUrl, app), [apiUrl]);

    // Fetch and synchronize root folder structure
    const reloadFolders = React.useCallback(() => {
        return api
            .withErrorHandling()
            .fmFolders()
            .then(res => {
                const t = [{
                    id: "/",
                    key: "/",
                    title: "Root",
                    children: res.data,
                    isLeaf: !!res.data.length,
                }];
                setFolders(t);
                return t;
            });
    }, [api]);

    // The open folder, for the reloads at the end of an action: the user may have opened another one meanwhile
    const openFolder = React.useRef(null);
    openFolder.current = selectedFolder;
    // Each request gets a number: only the answer to the latest one is shown
    const filesRequest = React.useRef(0);

    // Fetch files belonging to the active directory. Resolves to them, or to null when another request took its place
    const reloadFiles = React.useCallback(() => {
        const request = ++filesRequest.current;
        const isLatest = () => request === filesRequest.current;
        setFiles([]);
        if (!openFolder.current) return Promise.resolve(null);
        setFilesLoading(true);
        return api
            .withErrorHandling()
            .fmFiles(openFolder.current.id)
            .then(res => {
                if (!isLatest()) return null;
                setFiles(res.data);
                return res.data;
            })
            .finally(() => isLatest() && setFilesLoading(false));
    }, [api]);

    // To call after deleting or renaming an entry: the clipboard holds paths
    const updateClipboard = React.useCallback((id, renamed = null) => {
        setClipboard(previous => clipboardAfterChange(previous, id, renamed));
    }, []);

    // Initialize root directory and storage statistics on mount
    React.useEffect(() => {
        setClipboard(null);
        reloadFolders().then(t => setSelectedFolder(t[0]));
        api.withErrorHandling().fmInfo().then(res => setInfo(res.data));
    }, [api]);

    // Refresh directory content when selection changes
    React.useEffect(() => {
        reloadFiles().then(() => setSelectedFile(null));
    }, [selectedFolder?.id]);

    // Update selected folder and automatically dismiss the mobile navigation drawer
    const handleSelectFolder = React.useCallback((folder) => {
        setSelectedFolder(folder);
        if (isMobile) {
            setTreeDrawerOpen(false);
        }
    }, [isMobile]);

    // antd reports the three sizes in px
    const onSplitterResize = (sizes) => {
        const total = sizes.reduce((sum, size) => sum + size, 0);
        const percentage = (size) => `${(size / total) * 100}%`;
        if (showTree) {
            setTreeSize(percentage(sizes[0]));
        }
        if (showPreview) {
            setPreviewSize(percentage(sizes[2]));
        }
    };

    return (
        <FileManagerContext value={{
            // TODO sfruttare l'info, mostrare la pienezza del disco e usare i flag per abilitare o no certe impostazioni
            info, setInfo,
            selectedFolder, setSelectedFolder: handleSelectFolder,
            selectedFile, setSelectedFile,
            clipboard, setClipboard, updateClipboard,
            folders, reloadFolders,
            files, reloadFiles, filesLoading,
            treeDrawerOpen, setTreeDrawerOpen,
            showTree, setShowTree,
            showPreview, setShowPreview,
            isMobile,
            readOnly,
            api,
            runBulkAction,
        }}>
            {bulkActionDialog}
            {/* Full-height container without document-level scrollbars */}
            <Layout style={{ height: '100%', width: '100%', display: 'flex', flexDirection: 'column', overflow: 'hidden' }}>
                <div style={{ flexShrink: 0 }}>
                    <FileManagerToolbar />
                </div>

                <Layout.Content style={{ flex: 1, minHeight: 0, overflow: 'hidden', display: 'flex' }}>
                    {isMobile ? (
                        <>
                            {/* Mobile layout: Primary table view */}
                            <div style={{ flex: 1, paddingLeft: 8, paddingRight: 8, paddingBottom: 8, height: '100%', width: '100%', overflow: 'hidden' }}>
                                <FilesTable />
                            </div>

                            {/* Mobile directory navigation drawer */}
                            <Drawer
                                title="Folders"
                                placement="left"
                                size="100%"
                                onClose={() => setTreeDrawerOpen(false)}
                                closable={{ placement: 'end' }}
                                destroyOnHidden
                                open={treeDrawerOpen}
                                styles={{
                                    body: { paddingLeft: 8, paddingRight: 8, paddingTop: 0, paddingBottom: 8, height: '100%', overflow: 'hidden' }
                                }}
                            >
                                <FoldersTree />
                            </Drawer>

                            {/* Mobile bottom preview drawer */}
                            <Drawer
                                placement="bottom"
                                size="80%"
                                open={showPreview}
                                onClose={() => setShowPreview(false)}
                                closable={{ placement: 'end' }}
                                destroyOnHidden
                                title={null}
                                styles={{
                                    header: { display: 'none' }, // Header is delegated to FilePreview component
                                    body: { paddingLeft: 8, paddingRight: 8, paddingTop: 0, paddingBottom: 8, height: '100%', overflow: 'hidden' }
                                }}
                            >
                                <FilePreview />
                            </Drawer>
                        </>
                    ) : (
                        /* Desktop layout: Multi-panel resizable Splitter. The three panels are always there, a hidden one has
                           size 0: adding or removing a panel (or a key on the Splitter) would remount the files table, which
                           would lose its sorting, filters and scroll position */
                        <Splitter
                            className="fm-splitter"
                            style={{ height: '100%', width: '100%', paddingBottom: 8 }}
                            onResize={onSplitterResize}
                        >
                            {/* Folders tree panel */}
                            <Splitter.Panel
                                className="fm-side-panel"
                                style={showTree ? PANEL_STYLE : HIDDEN_PANEL_STYLE}
                                size={showTree ? treeSize : 0}
                                min={200}
                                max="40%"
                                resizable={showTree}
                            >
                                {showTree && <FoldersTree />}
                            </Splitter.Panel>

                            {/* Files table main pane: it takes the space left by the other two */}
                            <Splitter.Panel style={{ ...PANEL_STYLE, minWidth: 0 }}>
                                <FilesTable />
                            </Splitter.Panel>

                            {/* Right-hand file preview panel */}
                            <Splitter.Panel
                                className="fm-side-panel"
                                style={showPreview ? PANEL_STYLE : HIDDEN_PANEL_STYLE}
                                size={showPreview ? previewSize : 0}
                                min={200}
                                max="40%"
                                resizable={showPreview}
                            >
                                {showPreview && <FilePreview />}
                            </Splitter.Panel>
                        </Splitter>
                    )}
                </Layout.Content>
            </Layout>
        </FileManagerContext>
    );
}
