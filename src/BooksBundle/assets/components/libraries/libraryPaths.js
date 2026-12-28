/**
 * The addresses of the pages, all below their library: /libraries/{library}/all, …/shelves, …/shelves/{shelf},
 * …/shelves/none, …/notes, …/files, …/books/{book} and …/books/{book}/edit. Every link is built here; components get the ones of
 * the library shown from useLibrary().
 */

/**
 * @typedef {Object} LibraryPaths
 * @property {string} home the first page: All books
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
        home: `${root}/all`,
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

/** The same pages of the library shown last, for the navbar of the home page: these addresses redirect */
export const LAST_LIBRARY_PATHS = {
    all: '/library/all',
    shelves: '/library/shelves',
    notes: '/library/notes',
    files: '/files',
};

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
