import React from "react";

/**
 * Opens the "Add books" drawer of the library pages (mounted once by MainLayout).
 *
 * @typedef {Object} BookAddState
 * @property {(folder?: ?string) => void} openBookAdd opens the drawer; with a folder of the library ("/Overlord"),
 *           it shows only the new files below that folder (a shelf page)
 */

/** @type {React.Context<?BookAddState>} */
export const BookAddContext = React.createContext(null);
BookAddContext.displayName = "BookAddContext";

/**
 * @returns {BookAddState}
 */
export function useBookAdd() {
    const ctx = React.useContext(BookAddContext);
    if (!ctx) {
        throw new Error("useBookAdd must be used inside <MainLayout>");
    }
    return ctx;
}
