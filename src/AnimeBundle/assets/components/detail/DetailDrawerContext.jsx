import React from "react";

/**
 * Contexts of the detail drawer (see DetailDrawerProvider). A module of its own, without components: the pages, the
 * detail contents and the provider all import it, and none of them imports another through it.
 */

/**
 * What a detail shows. The tracker is always explicit for the tracker types (season_folder, list_anime, list_manga):
 * a detail never reads the tracker selected in the page, because a season folder opened from a download is the one of
 * the download's trigger tracker. A download has no tracker (null).
 *
 * @typedef {'download'|'season_folder'|'list_anime'|'list_manga'} DetailType
 * @typedef {{type: DetailType, tracker?: ?string, id: number}} DetailTarget
 */

/**
 * @typedef {Object} DetailDrawerState what the pages and the details share
 * @property {(target: DetailTarget) => void} openDetail opens a detail: from a page it starts a new drawer, from
 *           inside a detail it replaces the shown one and keeps it on the stack ("Back" returns to it)
 * @property {(target: DetailTarget) => void} removeDetail takes what does not exist any more out of the drawer: the
 *           previous detail shows again, or the drawer closes when it was the only one
 * @property {number} libraryVersion bumped after a season folder was created, edited or deleted and after a recovery
 *           (files and records moved): tables, banners and open details reload when it changes
 * @property {() => void} notifyLibraryChanged bumps libraryVersion
 * @property {number} downloadsVersion bumped when a download changed (retry, provider switch, cancellation, deletion,
 *           "Add download" from a detail) without any file moving. The views that depend on the downloads listen to it: the "Add download"
 *           preview (out of date), the season folder and anime details, and their tables (missing episodes). A table never
 *           remounts on it, so it keeps its page and filters
 * @property {() => void} notifyDownloadsChanged bumps downloadsVersion
 * @property {number} pendingCheckVersion bumped when a season folder operation may have been left waiting for its
 *           recovery (a failed operation, a 409 of a retry or provider switch, the detail drawer closing): the
 *           recovery banners check the pending operation again
 * @property {() => void} requestPendingCheck bumps pendingCheckVersion
 */

/** @type {React.Context<?DetailDrawerState>} */
export const DetailDrawerContext = React.createContext(null);
DetailDrawerContext.displayName = "DetailDrawerContext";

/**
 * @typedef {Object} DetailHostState what an anime detail content needs from the provider around it (Back and Close
 *           come from the shared drawer: useDetailShell of the CoreBundle DetailDrawer)
 * @property seasonFolderDialog the useSeasonFolderDialog() of the drawer: create or edit a season folder for an
 *           explicit tracker, above the detail
 * @property {(tracker: string, season: Object) => void} openSeasonFolderDelete opens the delete drawer of a season
 *           folder of that tracker, above the detail
 * @property {(prefill: DownloadAddPrefill, returnTo?: ?DetailTarget) => void} openDownloadAdd opens "Add download" with
 *           these episodes already chosen, above the detail. returnTo is the detail opened again when "Add download"
 *           closes and no detail is open any more (one opened from its rows was closed)
 */

/** @type {React.Context<?DetailHostState>} */
export const DetailHostContext = React.createContext(null);
DetailHostContext.displayName = "DetailHostContext";

/**
 * The detail drawer of the app: openDetail and the "library changed" and "check the pending operation" signals.
 *
 * @returns {DetailDrawerState}
 */
export function useDetailDrawer() {
    const ctx = React.useContext(DetailDrawerContext);
    if (!ctx) {
        throw new Error("useDetailDrawer must be used inside <DetailDrawerProvider>");
    }
    return ctx;
}

/**
 * The provider around an anime detail content: the season folder dialogs and "Add download", which are rendered next to
 * the drawer (not inside it) so that they and their confirmations appear above it.
 *
 * @returns {DetailHostState}
 */
export function useDetailHost() {
    const ctx = React.useContext(DetailHostContext);
    if (!ctx) {
        throw new Error("useDetailHost must be used inside a detail content of <DetailDrawerProvider>");
    }
    return ctx;
}
