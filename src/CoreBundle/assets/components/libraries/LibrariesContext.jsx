import React from "react";

/**
 * Contexts of the libraries. A module of its own, without components: the providers and the pages both import it.
 *
 * What differs between the sites that have libraries, one constant object for each site:
 *
 * @typedef {Object} LibrariesSite
 * @property {string} title title of the page without libraries ("Books", "Manga")
 * @property {string} adminRole who manages the libraries
 * @property {string} storageKey where the browser keeps the library shown last ("books.library", "manga.library")
 * @property {string} rootsVariable environment variable with the allowed folders ("BOOKS_LIBRARY_ROOTS")
 * @property {(libraryId: number|string) => Object} paths the addresses of the pages of a library; `home` is the first one
 * @property {(pathname: string, libraryId: number) => string} samePageIn the page of another library that matches the
 *           one shown
 * @property {(library: LibrarySummary) => number} count shown next to the name in the selector
 * @property {(library: LibrarySummary) => string} describe "12 books, 3 shelves"
 * @property {(library: LibrarySummary) => {disabledReason: ?string, description: string}} deletion for the Delete
 *           button: why it does not work now, and what the confirmation says
 *
 * @typedef {Object} LibrarySummary with the counts of the site, which only LibrariesSite reads
 * @property {number} id
 * @property {string} name
 * @property {string} [base_path] the folder on the server, only for the admins of the libraries
 *
 * @typedef {Object} LibrariesState
 * @property {LibrariesSite} site
 * @property {import("@CoreBundle/components/libraries/librariesApi").LibrariesAPI} api
 * @property {boolean} isAdmin the user manages the libraries; false while the user is not loaded yet
 * @property {?LibrarySummary[]} libraries every library by name; null until they are loaded
 * @property {?string} error why the last request failed; the libraries loaded before stay
 * @property {() => Promise<void>} reload
 * @property {() => void} openManage opens the "Manage libraries" drawer (admins)
 */

/** @type {React.Context<?LibrariesState>} */
export const LibrariesContext = React.createContext(null);
LibrariesContext.displayName = "LibrariesContext";

/**
 * The libraries of the site, loaded once by LibrariesProvider
 *
 * @returns {LibrariesState}
 */
export function useLibraries() {
    const ctx = React.useContext(LibrariesContext);
    if (!ctx) {
        throw new Error("useLibraries must be used inside <LibrariesProvider>");
    }
    return ctx;
}

/**
 * @typedef {Object} LibraryState
 * @property {number} libraryId the library of the address
 * @property {Object} paths the addresses of its pages (LibrariesSite.paths)
 */

/** @type {React.Context<?LibraryState>} */
export const LibraryContext = React.createContext(null);
LibraryContext.displayName = "LibraryContext";

/**
 * The library shown, from the address (LibraryRoute). The API client of the site works on the same one.
 *
 * @returns {LibraryState}
 */
export function useLibrary() {
    const ctx = React.useContext(LibraryContext);
    if (!ctx) {
        throw new Error("useLibrary must be used inside <LibraryRoute>");
    }
    return ctx;
}
