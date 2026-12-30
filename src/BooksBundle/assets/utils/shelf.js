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
 * How many volumes of the series are in the shelf. Null when the total is not known, or is behind the shelf.
 *
 * @param {{volumes_count: number, metadata: ?Object}} shelf
 * @returns {?{have: number, total: number, noun: string}}
 */
export function ownedOf({ volumes_count: have, metadata }) {
    const total = metadata?.total_volumes;
    return have > 0 && total >= have ? { have, total, noun: 'volumes' } : null;
}

/**
 * Where the main button of a shelf leads: to the book the server says to go on with, else to the first one that is left.
 * The server gives none when the books were marked as read without being opened, or when only a sub-folder has some left.
 *
 * @param {{continue: ?{book_id: number, title: string, fraction: number}, last_read: ?string}} shelf
 * @param {{books: Object[]}[]} groups the folders of the shelf in their order, with the books in any order
 * @returns {?{bookId: number, label: string, note: string}} null when no book has its file
 */
export function mainAction({ continue: next, last_read: lastRead }, groups) {
    if (next) {
        const percent = Math.floor(next.fraction * 100);
        return { bookId: next.book_id, label: 'Continue', note: percent > 0 ? `${next.title}, ${percent}%` : next.title };
    }
    const books = groups.flatMap(group => [...group.books].sort(compareVolumes)).filter(book => !book.missing);
    if (books.length === 0) {
        return null;
    }
    const left = books.find(book => (book.book_progress?.fraction ?? 0) < 1);
    const book = left ?? books[0];
    const label = lastRead ? 'Continue' : 'Start reading';
    return { bookId: book.id, label: left ? label : 'Read again', note: book.book_metadata?.title || book.url.split('/').pop() };
}
