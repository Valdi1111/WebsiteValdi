/**
 * The addresses of the pages, all below their library but the list: /libraries/{library}, …/files, …/series/{series} and
 * …/parts/{part}. Every link is built here. The pages of a library get its addresses from useLibrary(). What can be in
 * another library (what the user owns of the list, the volumes to come) tells its library.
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

/** The list of the trackers, the same for every library */
export const LIST_PATH = '/list';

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
