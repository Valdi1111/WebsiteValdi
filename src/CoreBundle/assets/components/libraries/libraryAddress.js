/**
 * The library of an address, and the one shown last: it is kept per browser, under the key of the site
 * (LibrariesSite.storageKey), and is where the addresses without a library lead ("/", the PWA shortcuts).
 */

/**
 * The id of an address, or null when it cannot be one
 *
 * @param {?string} value
 * @returns {?number}
 */
export function parseId(value) {
    return /^[1-9]\d{0,9}$/.test(value ?? '') ? Number(value) : null;
}

/**
 * @param {string} storageKey
 * @param {number} libraryId
 */
export function rememberLibrary(storageKey, libraryId) {
    try {
        localStorage.setItem(storageKey, String(libraryId));
    } catch {
        // No storage (private browsing, quota): the lowest id is used next time
    }
}

/**
 * Where to go without a library in the address: the one shown last if it still exists, else the lowest id
 *
 * @param {string} storageKey
 * @param {{id: number}[]} libraries
 * @returns {?number} null when there are no libraries
 */
export function defaultLibraryId(storageKey, libraries) {
    let last = null;
    try {
        last = parseId(localStorage.getItem(storageKey));
    } catch {
        // As above
    }
    if (libraries.some(library => library.id === last)) {
        return last;
    }
    return libraries.length > 0 ? Math.min(...libraries.map(library => library.id)) : null;
}
