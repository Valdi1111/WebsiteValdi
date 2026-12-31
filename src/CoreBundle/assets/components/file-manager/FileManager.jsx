import { withErrorHandling } from "@CoreBundle/api-utils";
import { useActivityEnd } from "@CoreBundle/components/activity/ActivityProvider";
import { folderOfLink, isInTree, isWithin, nearestInTree, parentId, ROOT_ID } from "@CoreBundle/components/file-manager/address";
import FileManagerContext from "@CoreBundle/components/file-manager/FileManagerContext";
import createFileManagerApi from "@CoreBundle/components/file-manager/FileManagerApi";
import FilePreview from "@CoreBundle/components/file-manager/preview/FilePreview";
import FoldersTree from "@CoreBundle/components/file-manager/folders/FoldersTree";
import { clipboardAfterChange } from "@CoreBundle/components/file-manager/files/clipboard";
import FilesTable from "@CoreBundle/components/file-manager/files/FilesTable";
import useFilesView from "@CoreBundle/components/file-manager/files/useFilesView";
import FileManagerToolbar from "@CoreBundle/components/file-manager/FileManagerToolbar";
import usePositions from "@CoreBundle/components/file-manager/playback/usePositions";
import SearchResults from "@CoreBundle/components/file-manager/search/SearchResults";
import useFileSearch from "@CoreBundle/components/file-manager/search/useFileSearch";
import useFolderAddress from "@CoreBundle/components/file-manager/useFolderAddress";
import EntryTagsDrawer from "@CoreBundle/components/file-manager/tags/EntryTagsDrawer";
import { withChangedTags } from "@CoreBundle/components/file-manager/tags/fileTags";
import ManageTagsDrawer from "@CoreBundle/components/file-manager/tags/ManageTagsDrawer";
import useFileTags from "@CoreBundle/components/file-manager/tags/useFileTags";
import useBulkAction from "@CoreBundle/components/selection/useBulkAction";
import { Layout, Splitter, Drawer, Grid, App } from "antd";
import React from "react";
import "./FileManager.css";

const { useBreakpoint } = Grid;

// Side panels of the desktop splitter, shown or hidden (size 0). A hidden panel has no padding, or it would keep a width
const PANEL_STYLE = { height: '100%', overflow: 'hidden', paddingLeft: 8, paddingRight: 8 };
const HIDDEN_PANEL_STYLE = { height: '100%', overflow: 'hidden' };

// The files table during a search: out of sight, but with its size, so that it does not lose its place. Not with
// `visibility`, which antd sets again on some of its icons
const HIDDEN_TABLE_STYLE = { position: 'absolute', inset: 0, opacity: 0, pointerEvents: 'none' };

const NO_FILES = [];

/**
 * Shows nothing. It renders again at each step of an operation, every 2 seconds, and the file manager with its table does
 * not.
 */
function ActivityEnds({ onEnd }) {
    useActivityEnd(onEnd);
    return null;
}

/**
 * Root File Manager component.
 * Manages global file system states, collapsible desktop panels, and responsive mobile drawers.
 *
 * The open folder is the one of the address of the page (useFolderAddress):
 * - a folder that does not exist (deleted, renamed, or a wrong link) opens the nearest one above it that does, with a
 *   message; the address follows;
 * - ?file= highlights a file of the folder and opens its preview (not when it comes from "Open folder" of a search
 *   result, where the preview stays as it is); it leaves the address once another file is chosen or
 *   the preview is closed;
 * - ?q= searches a text and ?tags= some tags: the results (SearchResults) take the place of the tree and the table, which
 *   are kept as they are. A link to a search loads nothing else until the folder is shown.
 *
 * @param {string} apiUrl the file manager routes of the server
 * @param {string} address where the page is, without a "/" at its end. Its route must also match everything below it
 * @param {boolean} [readOnly] hides what changes the files
 */
export default function FileManager({ apiUrl, address, readOnly = false }) {
    const [info, setInfo] = React.useState(null);
    const [showPreview, setShowPreview] = React.useState(false);
    // The file chosen in the table and the one chosen in the results of a search: closing the search shows the first again
    const [folderFile, setFolderFile] = React.useState(null);
    const [resultFile, setResultFile] = React.useState(null);
    const [clipboard, setClipboard] = React.useState(null);
    const [treeDrawerOpen, setTreeDrawerOpen] = React.useState(false);
    // The tree next to the table, from md up. On a tablet it takes the room of the names: hidden until it is asked for
    const [showTree, setShowTree] = React.useState(() => window.matchMedia('(min-width: 992px)').matches);
    const [view, setView] = useFilesView();
    // The entries whose tags are in the drawer, null when it is closed
    const [taggedEntries, setTaggedEntries] = React.useState(null);
    const [managesTags, setManagesTags] = React.useState(false);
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

    const {
        folder: selectedFolder, fileName, fromPage, searching, query, tags: tagFilter, inFolder: searchInFolder, visit,
        openFolder, dropFile, search, moveSearch, closeSearch, addressOf, linkTo,
    } = useFolderAddress(address);
    const searchingRef = React.useRef(searching);
    searchingRef.current = searching;
    // Until a result is chosen the preview keeps the file it had
    const selectedFile = searching ? resultFile ?? folderFile : folderFile;
    const setSelectedFile = React.useCallback(file => (searchingRef.current ? setResultFile : setFolderFile)(file), []);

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

    const positions = usePositions(api, listing.folderId, listing.files);
    const { tags, setTags, reloadTags } = useFileTags(api, listing.files);
    const searchResults = useFileSearch(api, query, tagFilter, searchInFolder ? selectedFolder.id : ROOT_ID);

    // A link to a search does not need the tree until the search is closed
    const treeAsked = React.useRef(false);

    // Fetch and synchronize root folder structure
    const reloadFolders = React.useCallback(() => {
        treeAsked.current = true;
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

    const listingRef = React.useRef(listing);
    listingRef.current = listing;

    // Fetch files belonging to the active directory. Resolves to them, or to null when they could not be loaded or
    // another request took their place. With `quiet` the files shown stay until the new ones are here, and when they
    // cannot be loaded, so the table keeps its place
    const reloadFiles = React.useCallback(async ({ quiet = false } = {}) => {
        const request = ++filesRequest.current;
        const folderId = openFolderId.current;
        const keeps = quiet && listingRef.current.folderId === folderId && listingRef.current.state === 'loaded';
        if (searchingRef.current && !keeps) {
            setListing({ folderId: null, files: NO_FILES, state: 'loading' });
            return null;
        }
        const isLatest = () => request === filesRequest.current;
        if (!keeps) {
            setListing({ folderId, files: NO_FILES, state: 'loading' });
        }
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
            if (keeps) {
                return null;
            }
            setListing({ folderId, files: NO_FILES, state: 'failed' });
            withErrorHandling(() => Promise.reject(error), message).catch(() => {});
            return null;
        }
    }, [api, app.message, message, findNearestFolder, openFolder]);

    // To call after an entry was deleted (no `renamed`), or renamed or moved: the clipboard, the results of the search,
    // the preview and the address hold paths. The address changes in place, since the old one leads nowhere
    const { entryChanged: resultChanged } = searchResults;
    const entryChanged = React.useCallback((id, renamed = null) => {
        setClipboard(previous => clipboardAfterChange(previous, id, renamed));
        resultChanged(id, renamed);
        const unlessGone = file => (file && isWithin(file.id, id) ? null : file);
        setFolderFile(unlessGone);
        setResultFile(unlessGone);
        const open = openFolderId.current;
        if (isWithin(open, id)) {
            const next = renamed ? renamed.id + open.slice(id.length) : parentId(id);
            if (searchingRef.current) {
                moveSearch(next);
            } else {
                openFolder(next, { replace: true });
            }
        }
    }, [openFolder, moveSearch, resultChanged]);

    const { tagsChanged: resultTagsChanged } = searchResults;
    const changeTags = React.useCallback(async (entries, change) => {
        const { data } = await api.withErrorHandling().fmChangeTags(entries.map(({ id }) => id), change);
        setTags(data.tags);
        setListing(previous => ({ ...previous, files: withChangedTags(previous.files, data.files) }));
        resultTagsChanged(data.files);
        const update = file => file && withChangedTags([file], data.files)[0];
        setFolderFile(update);
        setResultFile(update);
        setTaggedEntries(previous => previous && withChangedTags(previous, data.files));
    }, [api, setTags, resultTagsChanged]);
    const manageTags = React.useCallback(() => setManagesTags(true), []);

    // The worker has copied files into the open folder, or moved them out of it, whoever asked for it
    const onActivityEnd = async ({ link, pages }) => {
        // The folder it made when it extracted an archive, whatever folder is open
        const made = link && folderOfLink(address, link);
        if (made && treeAsked.current && !isInTree(folders, made)) {
            reloadFolders().catch(() => {});
        }
        if (!pages?.some(page => folderOfLink(address, page) === selectedFolder.id)) {
            return;
        }
        const reloaded = await reloadFiles({ quiet: true });
        if (reloaded !== null) {
            const ids = new Set(reloaded.map(({ id }) => id));
            files.filter(({ id }) => !ids.has(id)).forEach(({ id }) => entryChanged(id));
        }
    };

    const openFolderOf = React.useCallback(
        entry => openFolder(parentId(entry.id), { fileName: entry.type === 'folder' ? null : entry.title }),
        [openFolder],
    );

    const showFile = React.useCallback(
        file => openFolder(parentId(file.id), { fileName: file.title, preview: true }),
        [openFolder],
    );

    React.useEffect(() => {
        setClipboard(null);
    }, [api]);

    // The space of the disk of the open folder: a root can have folders on several disks. The one before stays until the
    // answer. A failure is not told here: the listing, or the search, has the same one
    React.useEffect(() => {
        let isOpen = true;
        api.fmInfo(selectedFolder.id).then(({ data }) => isOpen && setInfo(data), () => {});
        return () => {
            isOpen = false;
        };
    }, [api, selectedFolder.id]);

    // Another folder was opened, here or with the browser's back button
    React.useEffect(() => {
        setFolderFile(null);
        setLinkedFile(null);
    }, [selectedFolder.id]);

    // What the page shows: the folder, or the results
    React.useEffect(() => {
        if (isMobile) {
            // Its drawer covers the page
            setShowPreview(false);
        }
        setResultFile(null);
        if (searching) {
            return;
        }
        if (!treeAsked.current) {
            reloadFolders().catch(() => {});
        }
        // Not when a search is closed: the files are still there
        if (!listed || listing.state === 'failed') {
            reloadFiles();
        }
    }, [selectedFolder.id, searching]);

    // The file of the address, once the files of its folder are here
    React.useEffect(() => {
        if (fileName === null || !listed || listing.state !== 'loaded' || linkedFile?.visit === visit) {
            return;
        }
        const file = files.find(entry => entry.type !== 'folder' && entry.title === fileName);
        setLinkedFile({ visit, id: file?.id ?? null });
        if (file) {
            setFolderFile(file);
            if (!fromPage) {
                setShowPreview(true);
            }
        } else {
            app.message.warning(`The file "${fileName}" is not in this folder any more`, 6);
        }
    }, [fileName, visit, listed, listing, linkedFile]);

    // Then the address keeps it only as long as it is the one shown
    React.useEffect(() => {
        if (fileName !== null && linkedFile?.visit === visit && (!showPreview || (folderFile?.id ?? '') !== linkedFile.id)) {
            dropFile();
        }
    }, [fileName, visit, linkedFile, showPreview, folderFile, dropFile]);

    // Open a folder and automatically dismiss the mobile navigation drawer
    const handleSelectFolder = React.useCallback((folder) => {
        openFolder(folder.id);
        if (isMobile) {
            setTreeDrawerOpen(false);
        }
    }, [isMobile, openFolder]);

    const treeShown = showTree && !searching;

    // antd reports the three sizes in px
    const onSplitterResize = (sizes) => {
        const total = sizes.reduce((sum, size) => sum + size, 0);
        const percentage = (size) => `${(size / total) * 100}%`;
        if (treeShown) {
            setTreeSize(percentage(sizes[0]));
        }
        if (showPreview) {
            setPreviewSize(percentage(sizes[2]));
        }
    };

    const contextValue = {
        // TODO use the flags of the info to turn some settings on or off
        info, setInfo,
        selectedFolder, setSelectedFolder: handleSelectFolder,
        selectedFile, setSelectedFile,
        linkedFile, linkTo, addressOf, openFolderOf, showFile,
        query, tagFilter, searching, searchInFolder, search, closeSearch, searchResults,
        tags, setTags, reloadTags, changeTags, editTags: setTaggedEntries, manageTags,
        clipboard, setClipboard,
        entryChanged,
        folders, reloadFolders,
        files, reloadFiles, filesLoading,
        positions,
        treeDrawerOpen, setTreeDrawerOpen,
        showTree, setShowTree,
        showPreview, setShowPreview,
        view, setView,
        isMobile,
        readOnly,
        api,
        runBulkAction,
    };
    // The tree and the table keep the context they had while a search is shown over them: they are memoized, so a folder
    // of hundreds of files does not render again at every change of the results
    const folderContext = React.useRef(contextValue);
    if (!searching) {
        folderContext.current = contextValue;
    }

    const filesPane = (
        <div style={{ position: 'relative', height: '100%', minWidth: 0 }}>
            <div inert={searching} style={searching ? HIDDEN_TABLE_STYLE : { height: '100%' }}>
                <FileManagerContext value={folderContext.current}>
                    <FilesTable />
                </FileManagerContext>
            </div>
            {searching && <SearchResults />}
        </div>
    );

    return (
        <FileManagerContext value={contextValue}>
            {bulkActionDialog}
            <EntryTagsDrawer entries={taggedEntries} onClose={() => setTaggedEntries(null)} />
            {!readOnly && <ManageTagsDrawer open={managesTags} onClose={() => setManagesTags(false)} />}
            <ActivityEnds onEnd={onActivityEnd} />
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
                                {filesPane}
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
                                style={treeShown ? PANEL_STYLE : HIDDEN_PANEL_STYLE}
                                size={treeShown ? treeSize : 0}
                                min={200}
                                max="40%"
                                resizable={treeShown}
                            >
                                {showTree && (
                                    <div inert={searching} style={{ height: '100%' }}>
                                        <FileManagerContext value={folderContext.current}>
                                            <FoldersTree />
                                        </FileManagerContext>
                                    </div>
                                )}
                            </Splitter.Panel>

                            {/* Files table main pane: it takes the space left by the other two */}
                            <Splitter.Panel style={{ ...PANEL_STYLE, minWidth: 0 }}>
                                {filesPane}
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
