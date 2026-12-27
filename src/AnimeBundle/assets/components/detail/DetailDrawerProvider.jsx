import { DetailDrawerContext, DetailHostContext } from "@AnimeBundle/components/detail/DetailDrawerContext";
import DownloadAddDrawer from "@AnimeBundle/components/downloads/DownloadAddDrawer";
import DownloadDetail from "@AnimeBundle/components/downloads/DownloadDetail";
import ListAnimeDetail from "@AnimeBundle/components/list-anime/ListAnimeDetail";
import ListMangaDetail from "@AnimeBundle/components/list-manga/ListMangaDetail";
import SeasonFolderDeleteModal from "@AnimeBundle/components/season-folders/SeasonFolderDeleteModal";
import SeasonFolderDetail from "@AnimeBundle/components/season-folders/SeasonFolderDetail";
import { useSeasonFolderDialog } from "@AnimeBundle/components/season-folders/SeasonFolderShortcut";
import DetailDrawer from "@CoreBundle/components/detail/DetailDrawer";
import { Result } from "antd";
import React from "react";
import { useLocation } from "react-router";

/**
 * Whether two detail targets show the same thing
 */
function sameTarget(a, b) {
    return a.type === b.type && (a.tracker ?? null) === (b.tracker ?? null) && Number(a.id) === Number(b.id);
}

/**
 * The content of one detail of the stack
 */
function DetailContent({ entry }) {
    switch (entry.type) {
        case "download":
            return <DownloadDetail id={entry.id} />;
        case "season_folder":
            return <SeasonFolderDetail tracker={entry.tracker} id={entry.id} />;
        case "list_anime":
            return <ListAnimeDetail tracker={entry.tracker} id={entry.id} />;
        case "list_manga":
            return <ListMangaDetail tracker={entry.tracker} id={entry.id} />;
        default:
            return <Result status="warning" title={`Unknown detail "${entry.type}"`} />;
    }
}

/**
 * The one detail host of the anime app, mounted in App inside the router and above the routes: every page opens its
 * details here with openDetail({type, tracker, id}) (see DetailDrawerContext), instead of a modal of its own. The
 * drawer and the layout of the details are the shared ones of the CoreBundle (DetailDrawer, DetailLayout); this
 * provider keeps the stack and gives the drawer Back and Close.
 *
 * - The drawer closes when the page changes (pathname).
 * - One drawer at a time: a detail opened from a page starts a new drawer; a detail opened from inside another
 *   replaces it and keeps it on a stack, and "Back" returns to it (loaded again: it may have changed). Closing the
 *   drawer clears the stack (once it has finished closing, so the content does not vanish during the animation).
 * - The season folder dialogs opened from a detail (create/edit via useSeasonFolderDialog, delete) are rendered here,
 *   next to the drawer and never inside it: a drawer nested in another gets a higher z-index than the confirmation
 *   modals of useReorganizationApply, which would open behind it. As siblings, each opening is a new drawer appended
 *   after the detail one, so it stacks above it, and its confirmation above it in turn; closing it shows the detail
 *   again.
 * - "Add download" opened from a detail with its episodes already chosen (openDownloadAdd, the missing episodes of a
 *   season folder or an anime) is a sibling too. Its rows open download details: the detail drawer is then below it, so
 *   it is built again to come out above (its stack stays: "Back" returns to the detail). Closing that detail shows "Add
 *   download" again; closing "Add download" shows the detail it was opened from.
 * - After a season folder was created, edited or deleted from a detail the library counts as changed
 *   (notifyLibraryChanged): the open detail, the tables and the banners reload. A deleted season folder leaves the
 *   stack (the previous detail shows again, or the drawer closes when it was the only one).
 * - A failed season folder operation, and the drawer closing, ask the recovery banners to check the pending
 *   operation again (requestPendingCheck): an operation may have been left waiting for its recovery.
 * - A download deleted from its detail or from the table leaves the stack in the same way (removeDetail).
 * - A successful retry, provider switch, cancellation or deletion, and "Add download" closed after a download (or replaced by a
 *   new one while still open below a detail), count as a download change (notifyDownloadsChanged, downloadsVersion), not
 *   as a library change: no file moved, so the tables keep their page and filters; the "Add download" preview becomes
 *   out of date, and the season folder and anime details and tables read the missing episodes again.
 */
export default function DetailDrawerProvider({ children }) {
    // The details opened in this drawer, the shown one last: {key, type, tracker, id}
    const [stack, setStack] = React.useState([]);
    const [open, setOpen] = React.useState(false);
    // Read by openDetail and afterOpenChange, which must see the latest value (not the one of their render)
    const openRef = React.useRef(false);
    const sequence = React.useRef(0);
    // "Add download" above the details: {key, prefill, returnTo}; a new key builds a new drawer for each opening
    const [addTarget, setAddTarget] = React.useState(null);
    const [addOpen, setAddOpen] = React.useState(false);
    // Read by openDownloadAdd, which must see the latest value (not the one of its render)
    const addOpenRef = React.useRef(false);
    const addSequence = React.useRef(0);
    // It was opened above the detail drawer, which is still open below it
    const coveredByAdd = React.useRef(false);
    // A new key builds the detail drawer again, above the drawers opened meanwhile
    const [drawerKey, setDrawerKey] = React.useState(0);

    const [libraryVersion, setLibraryVersion] = React.useState(0);
    const [pendingCheckVersion, setPendingCheckVersion] = React.useState(0);
    // A download changed (retry, provider switch, cancellation, deletion) without any file moving: not a library change
    const [downloadsVersion, setDownloadsVersion] = React.useState(0);
    const notifyLibraryChanged = React.useCallback(() => setLibraryVersion(version => version + 1), []);
    const notifyDownloadsChanged = React.useCallback(() => setDownloadsVersion(version => version + 1), []);
    const requestPendingCheck = React.useCallback(() => setPendingCheckVersion(version => version + 1), []);

    const openDetail = React.useCallback(({ type, tracker = null, id }) => {
        const entry = { key: ++sequence.current, type, tracker, id };
        const fromDetail = openRef.current;
        if (fromDetail && coveredByAdd.current) {
            coveredByAdd.current = false;
            setDrawerKey(key => key + 1);
        }
        setStack(current => {
            if (!fromDetail) {
                return [entry];
            }
            // The same detail again (e.g. a download listed in the season folder opened from it): nothing to stack
            const top = current.at(-1);
            return top && sameTarget(top, entry) ? current : [...current, entry];
        });
        openRef.current = true;
        setOpen(true);
    }, []);

    const back = React.useCallback(() => setStack(current => current.length > 1 ? current.slice(0, -1) : current), []);

    const close = React.useCallback(() => {
        openRef.current = false;
        setOpen(false);
    }, []);

    const afterOpenChange = React.useCallback(opened => {
        // Not when the drawer was opened again while closing
        if (!opened && !openRef.current) {
            setStack([]);
            // A preview or an action of the details may have met an operation left for the recovery
            requestPendingCheck();
        }
    }, [requestPendingCheck]);

    // Removes a detail that does not exist any more (a deleted season folder or download) from the stack; when nothing else is
    // left, the drawer closes instead (the stack is cleared after the animation)
    const stackRef = React.useRef(stack);
    stackRef.current = stack;
    const removeDetail = React.useCallback(target => {
        const rest = stackRef.current.filter(entry => !sameTarget(entry, target));
        if (rest.length === 0) {
            close();
        } else {
            setStack(rest);
        }
    }, [close]);

    // Create or edit a season folder, for the tracker the detail gives
    const seasonFolderDialog = useSeasonFolderDialog({ onApplied: notifyLibraryChanged, onFailed: requestPendingCheck });

    // Delete a season folder: {key, tracker, season}; a new key builds a new drawer for each opening (appended after
    // the detail drawer, so above it)
    const [deleteTarget, setDeleteTarget] = React.useState(null);
    const [deleteOpen, setDeleteOpen] = React.useState(false);
    const deleteSequence = React.useRef(0);
    const openSeasonFolderDelete = React.useCallback((tracker, season) => {
        setDeleteTarget({ key: ++deleteSequence.current, tracker, season });
        setDeleteOpen(true);
    }, []);
    const onDeleted = React.useCallback(() => {
        if (deleteTarget) {
            removeDetail({ type: "season_folder", tracker: deleteTarget.tracker, id: deleteTarget.season.id });
        }
        notifyLibraryChanged();
    }, [deleteTarget, removeDetail, notifyLibraryChanged]);

    const openDownloadAdd = React.useCallback((prefill, returnTo = null) => {
        // One still open (below a detail opened from its rows) is replaced without being closed, and only its closing
        // says that it sent a download: say it here. Together with the new drawer, which then starts from this version:
        // later, its preview would be out of date at once
        if (addOpenRef.current) {
            notifyDownloadsChanged();
        }
        addOpenRef.current = true;
        coveredByAdd.current = openRef.current;
        setAddTarget({ key: ++addSequence.current, prefill, returnTo });
        setAddOpen(true);
    }, [notifyDownloadsChanged]);
    const onAddOpenChange = React.useCallback(opened => {
        addOpenRef.current = opened;
        setAddOpen(opened);
        if (!opened) {
            coveredByAdd.current = false;
            // A detail opened from its rows took the place of the one below, and was closed
            if (!openRef.current && addTarget?.returnTo) {
                openDetail(addTarget.returnTo);
            }
        }
    }, [addTarget, openDetail]);

    const value = React.useMemo(() => ({
        openDetail,
        removeDetail,
        libraryVersion,
        notifyLibraryChanged,
        downloadsVersion,
        notifyDownloadsChanged,
        pendingCheckVersion,
        requestPendingCheck,
    }), [openDetail, removeDetail, libraryVersion, notifyLibraryChanged, downloadsVersion, notifyDownloadsChanged, pendingCheckVersion, requestPendingCheck]);

    // The drawer belongs to the page it was opened from: moving to another page (a menu entry, the browser's back or
    // forward) closes it
    const { pathname } = useLocation();
    const shownPathname = React.useRef(pathname);
    React.useEffect(() => {
        if (shownPathname.current !== pathname) {
            shownPathname.current = pathname;
            close();
            coveredByAdd.current = false;
            addOpenRef.current = false;
            setAddOpen(false);
        }
    }, [pathname, close]);

    const current = stack.at(-1) ?? null;
    const canGoBack = stack.length > 1;
    // Memoized on stable values (the dialog object itself is new at every render, its functions are not): the version
    // counters above change often, and every detail reads this context. The dialog element is rendered below, not
    // passed down
    const { openDialog, checkAndOpen, checking } = seasonFolderDialog;
    const host = React.useMemo(() => ({
        seasonFolderDialog: { openDialog, checkAndOpen, checking },
        openSeasonFolderDelete,
        openDownloadAdd,
    }), [openDialog, checkAndOpen, checking, openSeasonFolderDelete, openDownloadAdd]);

    return (
        <DetailDrawerContext value={value}>
            {children}
            <DetailDrawer key={drawerKey} open={open} onClose={close} afterOpenChange={afterOpenChange} canGoBack={canGoBack} onBack={back}>
                <DetailHostContext value={host}>
                    {/* Keyed by the stack entry: each detail starts from scratch, also when Back shows it again */}
                    {current && <DetailContent key={current.key} entry={current} />}
                </DetailHostContext>
            </DetailDrawer>
            {/* Siblings of the drawer, not children: see above */}
            {seasonFolderDialog.dialog}
            {addTarget && (
                <DownloadAddDrawer
                    key={addTarget.key}
                    open={addOpen}
                    setOpen={onAddOpenChange}
                    prefill={addTarget.prefill}
                    onSaved={notifyDownloadsChanged}
                />
            )}
            {deleteTarget && (
                <SeasonFolderDeleteModal
                    key={deleteTarget.key}
                    open={deleteOpen}
                    setOpen={setDeleteOpen}
                    tracker={deleteTarget.tracker}
                    season={deleteTarget.season}
                    onApplied={onDeleted}
                    onFailed={requestPendingCheck}
                />
            )}
        </DetailDrawerContext>
    );
}
