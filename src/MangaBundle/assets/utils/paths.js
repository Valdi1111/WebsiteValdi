/**
 * The addresses of the pages, all below their library: /libraries/{library}, …/files, …/series/{series} and
 * …/parts/{part}. Every link is built here. The pages of a library get its addresses from useLibrary(). What can be in
 * another library (the volumes to come) tells its library.
 */

/**
 * @typedef {Object} LibraryPaths
 * @property {string} home the first page: the library
 * @property {string} library
 * @property {string} files
 * @property {(id: number|string) => string} series
 * @property {(id: number|string) => string} part the reader, on a volume or a chapter
 */

/**
 * @param {number|string} libraryId
 * @returns {LibraryPaths}
 */
export function libraryPaths(libraryId) {
    const root = `/libraries/${libraryId}`;
    return {
        home: root,
        library: root,
        files: `${root}/files`,
        series: id => `${root}/series/${id}`,
        part: id => `${root}/parts/${id}`,
    };
}

/** The same pages of the library shown last, for the navbar of the home page: these addresses redirect */
export const LAST_LIBRARY_PATHS = { library: '/library', files: '/files' };

/**
 * The page of another library that matches the one shown: the files, or the library (also from the page of a series,
 * which the other library does not have). The search and the open folder stay behind.
 *
 * @param {string} pathname
 * @param {number} libraryId the library to go to
 * @returns {string}
 */
export function samePageIn(pathname, libraryId) {
    const { library, files } = libraryPaths(libraryId);
    return /^\/libraries\/[^/]+\/files(\/|$)/.test(pathname) ? files : library;
}
