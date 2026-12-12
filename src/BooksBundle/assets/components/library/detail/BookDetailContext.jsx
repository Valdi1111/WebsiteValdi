import React from "react";

/**
 * Context of the book detail drawer (see BookDetailProvider). A module of its own, without components: the cards
 * and the provider both import it.
 *
 * @typedef {Object} BookDetailState
 * @property {(id: number) => void} openBookDetail opens the detail drawer of a book ("About this book")
 */

/** @type {React.Context<?BookDetailState>} */
export const BookDetailContext = React.createContext(null);
BookDetailContext.displayName = "BookDetailContext";

/**
 * The book detail drawer of the library pages
 *
 * @returns {BookDetailState}
 */
export function useBookDetail() {
    const ctx = React.useContext(BookDetailContext);
    if (!ctx) {
        throw new Error("useBookDetail must be used inside <BookDetailProvider>");
    }
    return ctx;
}
