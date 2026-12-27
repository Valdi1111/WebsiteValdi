/**
 * The addresses of the pages, all below their library: /libraries/{library}/all, …/shelves, …/shelves/{shelf},
 * …/shelves/none, …/notes, …/files, …/books/{book} and …/books/{book}/edit. Every link is built here; components get the ones of
 * the library shown from useLibrary().
 */

/** The library shown last, kept per browser: where the addresses without a library lead ("/", the PWA shortcuts) */
const LAST_LIBRARY_KEY = "books.library";

/**
 * @typedef {Object} LibraryPaths
 * @property {string} all
 * @property {string} shelves
 * @property {string} notes
 * @property {string} files
 * @property {(id: number|string) => string} shelf the page of a shelf; `none` for the books in no shelf
 * @property {(id: number|string) => string} book the reader
 * @property {(id: number|string, noteId: number|string) => string} bookNote the reader, at a note
 * @property {(id: number|string) => string} bookEdit the EPUB editor
 */

/**
 * @param {number|string} libraryId
 * @returns {LibraryPaths}
 */
export function libraryPaths(libraryId) {
    const root = `/libraries/${libraryId}`;
    return {
        all: `${root}/all`,
        shelves: `${root}/shelves`,
        notes: `${root}/notes`,
        files: `${root}/files`,
        shelf: id => `${root}/shelves/${id}`,
        book: id => `${root}/books/${id}`,
        bookNote: (id, noteId) => `${root}/books/${id}?note=${noteId}`,
        bookEdit: id => `${root}/books/${id}/edit`,
    };
}

/**
 * The page of another library that matches the one shown: All books, Shelves (also from the page of a shelf, which the
 * other library does not have), Notes or Files. The search and the filters of the address stay behind.
 *
 * @param {string} pathname
 * @param {number} libraryId the library to go to
 * @returns {string}
 */
export function samePageIn(pathname, libraryId) {
    const section = pathname.match(/^\/libraries\/[^/]+\/(all|shelves|notes|files)(?:\/|$)/)?.[1] ?? 'all';
    return libraryPaths(libraryId)[section];
}

/**
 * The id of an address, or null when it cannot be one
 *
 * @param {?string} value
 * @returns {?number}
 */
export function parseId(value) {
    return /^[1-9]\d{0,9}$/.test(value ?? '') ? Number(value) : null;
}

export function rememberLibrary(libraryId) {
    try {
        localStorage.setItem(LAST_LIBRARY_KEY, String(libraryId));
    } catch {
        // No storage (private browsing, quota): the lowest id is used next time
    }
}

/**
 * Where to go without a library in the address: the one shown last if it still exists, else the lowest id
 *
 * @param {{id: number}[]} libraries
 * @returns {?number} null when there are no libraries
 */
export function defaultLibraryId(libraries) {
    let last = null;
    try {
        last = parseId(localStorage.getItem(LAST_LIBRARY_KEY));
    } catch {
        // As above
    }
    if (libraries.some(library => library.id === last)) {
        return last;
    }
    return libraries.length > 0 ? Math.min(...libraries.map(library => library.id)) : null;
}
