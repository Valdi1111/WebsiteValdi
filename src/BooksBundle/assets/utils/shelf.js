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
 * How many volumes of the main series are in the shelf. Null when there is none.
 *
 * @param {{series: {relation: ?string, owned: number, total: number}[]}} shelf
 * @returns {?{have: number, total: number, noun: string}}
 */
export function ownedOf({ series }) {
    const main = series.find(({ relation }) => relation === 'main');
    return main?.owned > 0 ? { have: main.owned, total: main.total, noun: 'volumes' } : null;
}

/**
 * What the title of a book adds to the name of its shelf: "Vol. 3: Mist" of "86, Vol. 3: Mist". The name, or what comes
 * before its subtitle, must be followed by a separator or by the volume.
 *
 * @param {string} title
 * @param {string} name
 * @returns {string} the whole title when it does not start with the name
 */
export function titleInShelf(title, name) {
    const words = text => [...text.matchAll(/[\p{L}\p{N}]+/gu)];
    const titleWords = words(title);
    // "Re:Saga" has no subtitle
    for (const start of [name, name.split(/:\s/)[0]]) {
        const names = words(start);
        if (names.length > 0 && names.every(([word], index) => word.toLowerCase() === titleWords[index]?.[0].toLowerCase())) {
            const last = titleWords[names.length - 1];
            return title.slice(last.index + last[0].length).match(/^[^\p{L}\p{N}]*?(?:[,:]\s*| - |\s(?=\(|vol))(.*[\p{L}\p{N}].*)$/iu)?.[1] ?? title;
        }
    }
    return title;
}

/**
 * Where the main button of a shelf leads: to the book the server says to go on with, else to the first one that is left.
 * The server gives none when the books were marked as read without being opened, or when only a sub-folder has some left.
 *
 * @param {{name: string, continue: ?{book_id: number, title: string, fraction: number}, last_read: ?string}} shelf
 * @param {{books: Object[]}[]} groups the folders of the shelf in their order, with the books in any order
 * @returns {?{bookId: number, label: string, note: string}} null when no book has its file
 */
export function mainAction({ name, continue: next, last_read: lastRead }, groups) {
    if (next) {
        const percent = Math.floor(next.fraction * 100);
        const title = titleInShelf(next.title, name);
        return { bookId: next.book_id, label: 'Continue', note: percent > 0 ? `${title}, ${percent}%` : title };
    }
    const books = groups.flatMap(group => [...group.books].sort(compareVolumes)).filter(book => !book.missing);
    if (books.length === 0) {
        return null;
    }
    const left = books.find(book => (book.book_progress?.fraction ?? 0) < 1);
    const book = left ?? books[0];
    const label = lastRead ? 'Continue' : 'Start reading';
    return { bookId: book.id, label: left ? label : 'Read again', note: titleInShelf(book.book_metadata?.title || book.url.split('/').pop(), name) };
}
