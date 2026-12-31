/** What the page of a shelf says of its books */

/** Natural order: "LN 2" before "LN 10" */
export const natural = (a, b) => (a ?? '').localeCompare(b ?? '', undefined, { numeric: true, sensitivity: 'base' });

/**
 * The order of the volumes: by their number in the series when both books have one, else by file name.
 *
 * @param {Object} a BookListItem
 * @param {Object} b BookListItem
 * @returns {number}
 */
export function compareVolumes(a, b) {
    const ai = a.book_metadata?.series_index;
    const bi = b.book_metadata?.series_index;
    if (ai != null && bi != null && Number(ai) !== Number(bi)) {
        return Number(ai) - Number(bi);
    }
    return natural(a.url, b.url);
}

/**
 * The number in the address of a series on RanobeDB: https://ranobedb.org/series/4602
 *
 * @param {string} text
 * @returns {?number} null for any other text
 */
export function ranobeDbId(text) {
    const match = /ranobedb\.org\/series\/(\d+)(?:[/?#]|$)/i.exec(text.trim());
    return match ? Number(match[1]) : null;
}

/** The page of a series on RanobeDB, which also lists the shops */
export const ranobeDbUrl = id => `https://ranobedb.org/series/${id}`;

/**
 * How many volumes of a series are there. Null when there is none.
 *
 * @param {?{owned: ?number, total: ?number}} series the main one of a shelf, or the one of a section
 * @returns {?{have: number, total: number, noun: string}}
 */
export function ownedOf(series) {
    return series?.owned > 0 ? { have: series.owned, total: series.total, noun: 'volumes' } : null;
}

/**
 * "3 new, 1 skipped", without the one that is 0. "Missing" is a word for the files that are gone.
 *
 * @param {number} count the volumes after the last one of the library
 * @param {number} skipped the ones before it that the library does not have
 * @returns {?string} null for 0 and 0
 */
export const newVolumesLabel = (count, skipped) => [count > 0 && `${count} new`, skipped > 0 && `${skipped} skipped`].filter(Boolean).join(', ') || null;

/**
 * The metadata of a shelf that the top of its page shows. The books right in its folder are usually its main series, which
 * the top is about. Without them each section has the description, the rating and the year of its own part, and the top
 * has none, unless an admin wrote the description of the shelf. With a single section everything is at the top.
 *
 * @param {{metadata: ?Object}} shelf
 * @param {{part: ?Object}[]} groups the sections of the page; `part` is null for the books right in the folder
 * @returns {?Object}
 */
export function metadataAtTop({ metadata }, groups) {
    if (metadata === null || groups.length < 2 || groups.some(({ part }) => part === null)) {
        return metadata;
    }
    return { ...metadata, description: metadata.locked.includes('description') ? metadata.description : null, rating: null, year: null };
}

/**
 * What the title of a book adds to the name of its shelf: "Vol. 3: Mist" of "86, Vol. 3: Mist". The name, or what comes
 * before its subtitle, must be followed by a separator or by the volume.
 *
 * @param {string} title
 * @param {string} name
 * @param {?string} [series] the title of the series of its sub-folder, which counts before the name
 * @returns {string} the whole title when it does not start with one of them
 */
export function titleInShelf(title, name, series = null) {
    const words = text => [...text.matchAll(/[\p{L}\p{N}]+/gu)];
    const titleWords = words(title);
    // "Re:Saga" has no subtitle
    for (const start of [series ?? '', name, name.split(/:\s/)[0]]) {
        const names = words(start);
        if (names.length > 0 && names.every(([word], index) => word.toLowerCase() === titleWords[index]?.[0].toLowerCase())) {
            const last = titleWords[names.length - 1];
            return title.slice(last.index + last[0].length).match(/^[^\p{L}\p{N}]*?(?:[,:]\s*| - |\s(?=\(|vol))(.*[\p{L}\p{N}].*)$/iu)?.[1] ?? title;
        }
    }
    return title;
}

/**
 * The series of a section, when it says more than the name of its folder: "Side Story: Year One" for "Side Story I".
 *
 * @param {{name: string, part: {ranobedb: ?{id: number, title: string}}}} group
 * @param {{name: string, ranobedb_id: ?number}} shelf
 * @returns {?string} without the name of the shelf. Null for the main series, whose name is at the top of the page
 */
export function seriesInShelf({ name: folder, part: { ranobedb } }, { name, ranobedb_id: mainId }) {
    if (ranobedb === null || ranobedb.id === mainId) {
        return null;
    }
    const title = titleInShelf(ranobedb.title, name);
    // A folder cannot have every character of a title: "Side Story - Year One"
    const isFolder = text => text.localeCompare(folder, undefined, { sensitivity: 'base', ignorePunctuation: true }) === 0;
    return isFolder(title) || isFolder(ranobedb.title) ? null : title;
}

/**
 * What a section is looked for with on MangaBaka: the title of its own series, else the name of the shelf without its
 * subtitle, and the one of the folder, such as "Saga Part 2".
 *
 * @param {{name: string, part: {ranobedb: ?{id: number, title: string}}}} group
 * @param {{name: string, ranobedb_id: ?number}} shelf
 * @returns {string}
 */
export function searchOfSection({ name: folder, part: { ranobedb } }, { name, ranobedb_id: mainId }) {
    return ranobedb && ranobedb.id !== mainId ? ranobedb.title : `${name.split(/:\s/)[0]} ${folder}`;
}

/**
 * The RanobeDB series to save for a section: only one that an admin chose. The form also has the one that the titles of the
 * books say, which would become a choice.
 *
 * @param {{ranobedb_id: ?number, ranobedb_manual: boolean}} settings the ones to save
 * @param {string[]} edited the fields that the admin changed
 * @returns {?number}
 */
export const chosenSeries = ({ ranobedb_id: id, ranobedb_manual: manual }, edited) => (manual || edited.includes('ranobedb_id') ? id : null);

/**
 * Where the main button of a shelf leads: to the book the server says to go on with, else to the first one that is left,
 * of the main series before the others. The server gives none when the books were marked as read without being opened, or
 * when only a sub-folder has some left.
 *
 * @param {{name: string, continue: ?{book_id: number, title: string, fraction: number}, last_read: ?string, main_series: ?{book_ids: number[]}}} shelf
 * @param {{books: Object[]}[]} groups the folders of the shelf in their order, with the books in any order
 * @returns {?{bookId: number, label: string, note: string}} null when no book has its file
 */
export function mainAction({ name, continue: next, last_read: lastRead, main_series: main }, groups) {
    if (next) {
        const percent = Math.floor(next.fraction * 100);
        const title = titleInShelf(next.title, name);
        return { bookId: next.book_id, label: 'Continue', note: percent > 0 ? `${title}, ${percent}%` : title };
    }
    const inFolders = groups.flatMap(group => [...group.books].sort(compareVolumes)).filter(book => !book.missing);
    // By volume, as the server gives them: the main series can be in several folders
    const inMain = (main?.book_ids ?? []).map(id => inFolders.find(book => book.id === id)).filter(Boolean);
    const books = [...inMain, ...inFolders];
    if (books.length === 0) {
        return null;
    }
    const left = books.find(book => (book.book_progress?.fraction ?? 0) < 1);
    const book = left ?? books[0];
    const label = lastRead ? 'Continue' : 'Start reading';
    return { bookId: book.id, label: left ? label : 'Read again', note: titleInShelf(book.book_metadata?.title || book.url.split('/').pop(), name) };
}
