import React from "react";

/**
 * Contexts of the libraries. A module of its own, without components: the providers and the pages both import it.
 *
 * @typedef {Object} LibrarySummary
 * @property {number} id
 * @property {string} name
 * @property {number} books_count
 * @property {number} shelves_count
 * @property {string} [base_path] the folder on the server, only for the books admins
 *
 * @typedef {Object} LibrariesState
 * @property {?LibrarySummary[]} libraries every library by name; null until they are loaded
 * @property {?string} error why the last request failed; the libraries loaded before stay
 * @property {() => Promise<void>} reload
 * @property {() => void} openManage opens the "Manage libraries" drawer (books admins)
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
 * @property {import("@BooksBundle/components/libraries/libraryPaths").LibraryPaths} paths the addresses of its pages
 */

/** @type {React.Context<?LibraryState>} */
export const LibraryContext = React.createContext(null);
LibraryContext.displayName = "LibraryContext";

/**
 * The library shown, from the address (LibraryRoute). The API client of useBackendApi() works on the same one.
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
