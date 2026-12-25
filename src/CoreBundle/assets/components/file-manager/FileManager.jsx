import { withErrorHandling } from "@CoreBundle/api-utils";
import { isWithin, nearestInTree, parentId, ROOT_ID } from "@CoreBundle/components/file-manager/address";
import FileManagerContext from "@CoreBundle/components/file-manager/FileManagerContext";
import createFileManagerApi from "@CoreBundle/components/file-manager/FileManagerApi";
import FilePreview from "@CoreBundle/components/file-manager/preview/FilePreview";
import FoldersTree from "@CoreBundle/components/file-manager/folders/FoldersTree";
import { clipboardAfterChange } from "@CoreBundle/components/file-manager/files/clipboard";
import FilesTable from "@CoreBundle/components/file-manager/files/FilesTable";
import FileManagerToolbar from "@CoreBundle/components/file-manager/FileManagerToolbar";
import useFolderAddress from "@CoreBundle/components/file-manager/useFolderAddress";
import useBulkAction from "@CoreBundle/components/selection/useBulkAction";
import { Layout, Splitter, Drawer, Grid, App } from "antd";
import React from "react";
import "./FileManager.css";

const { useBreakpoint } = Grid;

// Side panels of the desktop splitter, shown or hidden (size 0). A hidden panel has no padding, or it would keep a width
const PANEL_STYLE = { height: '100%', overflow: 'hidden', paddingLeft: 8, paddingRight: 8 };
const HIDDEN_PANEL_STYLE = { height: '100%', overflow: 'hidden' };

const NO_FILES = [];

/**
 * Root File Manager component.
 * Manages global file system states, collapsible desktop panels, and responsive mobile drawers.
 *
 * The open folder is the one of the address of the page (useFolderAddress):
 * - a folder that does not exist (deleted, renamed, or a wrong link) opens the nearest one above it that does, with a
 *   message; the address follows;
 * - ?file= highlights a file of the folder and opens its preview; it leaves the address once another file is chosen or
 *   the preview is closed.
 *
 * @param {string} apiUrl the file manager routes of the server
 * @param {string} address where the page is, without a "/" at its end. Its route must also match everything below it
 * @param {boolean} [readOnly] hides what changes the files
 */
export default function FileManager({ apiUrl, address, readOnly = false }) {
    const [info, setInfo] = React.useState(null);
    const [showPreview, setShowPreview] = React.useState(false);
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
    // The files of one folder: until the ones of the open folder are here, the ones of the previous folder do not count
    const [listing, setListing] = React.useState({ folderId: null, files: NO_FILES, state: 'loading' });
    // The file of the address once it was looked for: {visit, id}, id null when the folder does not have it
    const [linkedFile, setLinkedFile] = React.useState(null);

    const { folder: selectedFolder, fileName, visit, openFolder, dropFile, linkTo } = useFolderAddress(address);
    const listed = listing.folderId === selectedFolder.id;
    const files = listed ? listing.files : NO_FILES;
    const filesLoading = !listed || listing.state === 'loading';

    const screens = useBreakpoint();
    // Screen widths below md (768px) are treated as mobile devices
    const isMobile = !screens.md;

    // The dialog of the actions on several files is here, above the rows and menus that start them
    const { run: runBulkAction, dialog: bulkActionDialog } = useBulkAction();

    const app = App.useApp();
    // The same error once: with the disk not mounted every request of the page gives it
    const message = React.useMemo(() => ({
        ...app.message,
        error: (content, duration) => app.message.open({ key: content, type: 'error', content, duration }),
    }), [app.message]);
    const api = React.useMemo(() => createFileManagerApi(apiUrl, { message }), [apiUrl]);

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

    // Where to go when the folder `id` does not exist. The tree tells, loaded again: the one of the page may not know the
    // folders created meanwhile, and is out of date anyway. Null without a tree: then the root does not answer either (a
    // library that does not exist), and there is nowhere to go
    const findNearestFolder = React.useCallback(async (id) => {
        try {
            return nearestInTree(await reloadFolders(), id);
        } catch {
            return null;
        }
    }, [reloadFolders]);

    // The open folder, for the reloads at the end of an action: the user may have opened another one meanwhile
    const openFolderId = React.useRef(null);
    openFolderId.current = selectedFolder.id;
    // Each request gets a number: only the answer to the latest one is shown, and none once the page is left
    const filesRequest = React.useRef(0);
    React.useEffect(() => () => {
        filesRequest.current++;
    }, []);

    // Fetch files belonging to the active directory. Resolves to them, or to null when they could not be loaded or
    // another request took their place
    const reloadFiles = React.useCallback(async () => {
        const request = ++filesRequest.current;
        const isLatest = () => request === filesRequest.current;
        const folderId = openFolderId.current;
        setListing({ folderId, files: NO_FILES, state: 'loading' });
        try {
            const { data } = await api.fmFiles(folderId);
            if (!isLatest()) {
                return null;
            }
            setListing({ folderId, files: data, state: 'loaded' });
            return data;
        } catch (error) {
            // 404: no such folder; 400: a path that cannot be one. Each step goes up, so it ends at the root at the latest
            const isMissing = folderId !== ROOT_ID && [400, 404].includes(error.response?.status);
            const nearest = isLatest() && isMissing ? await findNearestFolder(folderId) : null;
            if (!isLatest()) {
                return null;
            }
            if (nearest !== null) {
                app.message.warning(`The folder "${folderId}" does not exist: this is the nearest one that does`, 6);
                openFolder(nearest, { replace: true });
                return null;
            }
            setListing({ folderId, files: NO_FILES, state: 'failed' });
            withErrorHandling(() => Promise.reject(error), message).catch(() => {});
            return null;
        }
    }, [api, app.message, message, findNearestFolder, openFolder]);

    // To call after an entry was deleted (no `renamed`) or renamed: the clipboard, the preview and the address hold
    // paths. The address changes in place, since the old one leads nowhere
    const entryChanged = React.useCallback((id, renamed = null) => {
        setClipboard(previous => clipboardAfterChange(previous, id, renamed));
        setSelectedFile(file => (file && isWithin(file.id, id) ? null : file));
        const open = openFolderId.current;
        if (isWithin(open, id)) {
            openFolder(renamed ? renamed.id + open.slice(id.length) : parentId(id), { replace: true });
        }
    }, [openFolder]);

    // Initialize the folder tree and storage statistics on mount
    React.useEffect(() => {
        setClipboard(null);
        reloadFolders().catch(() => {});
        api.withErrorHandling().fmInfo().then(res => setInfo(res.data), () => {});
    }, [api]);

    // Another folder was opened, here or with the browser's back button
    React.useEffect(() => {
        setSelectedFile(null);
        setLinkedFile(null);
        if (isMobile) {
            // Its drawer covers the page
            setShowPreview(false);
        }
        reloadFiles();
    }, [selectedFolder.id]);

    // The file of the address, once the files of its folder are here
    React.useEffect(() => {
        if (fileName === null || !listed || listing.state !== 'loaded' || linkedFile?.visit === visit) {
            return;
        }
        const file = files.find(entry => entry.type !== 'folder' && entry.title === fileName);
        setLinkedFile({ visit, id: file?.id ?? null });
        if (file) {
            setSelectedFile(file);
            setShowPreview(true);
        } else {
            app.message.warning(`The file "${fileName}" is not in this folder any more`, 6);
        }
    }, [fileName, visit, listed, listing, linkedFile]);

    // Then the address keeps it only as long as it is the one shown
    React.useEffect(() => {
        if (fileName !== null && linkedFile?.visit === visit && (!showPreview || (selectedFile?.id ?? '') !== linkedFile.id)) {
            dropFile();
        }
    }, [fileName, visit, linkedFile, showPreview, selectedFile, dropFile]);

    // Open a folder and automatically dismiss the mobile navigation drawer
    const handleSelectFolder = React.useCallback((folder) => {
        openFolder(folder.id);
        if (isMobile) {
            setTreeDrawerOpen(false);
        }
    }, [isMobile, openFolder]);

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
            linkedFile, linkTo,
            clipboard, setClipboard,
            entryChanged,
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
