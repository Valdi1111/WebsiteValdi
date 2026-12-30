import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { OPENED, useLive } from "@CoreBundle/components/live/LiveProvider";
import React from "react";

/**
 * Mercure topic of the books of every library, for every reader. It is an identifier for the hub only, so it keeps the
 * production host on dev too. The server side is Model/Channel: keep both in step.
 *
 * Its updates (BookUpdatePublisher) are {action: "book:add"|"book:recreate"|"book:remove", book: {id, library_id,
 * shelf_id}}, {action: "library", library: number} when many books or shelves of a library changed together, and
 * {action: "covers", books: number[]}, the books with covers that were not there before.
 */
export const BOOKS_TOPIC = "https://books.valdi.ovh/libraries";

const BOOK_ACTIONS = ['book:add', 'book:recreate', 'book:remove'];

/**
 * Loads a list of the library shown again when one of its books was added, read again or removed, when many things of the
 * library changed, and when the connection opens: what was published before it is lost.
 *
 * @param {(book: {id: number, library_id: number, shelf_id: ?number}) => boolean} isInList
 * @param {() => void} reload it can change at every render, as isInList
 */
export default function useBookUpdates(isInList, reload) {
    const { libraryId } = useLibrary();
    useLive(({ type, action, book, library }) => {
        if (type === OPENED || (action === 'library' && library === libraryId) || (BOOK_ACTIONS.includes(action) && isInList(book))) {
            reload();
        }
    });
}

/**
 * Loads a page again when covers it is waiting for were made: until then they have no address (BookCoverUrlGenerator).
 * The server tells it every 3 seconds at most (CoverWarmup).
 *
 * @param {number[]} waiting the ids of the books of the page with a cover that is not there
 * @param {() => void} reload
 */
export function useNewCovers(waiting, reload) {
    useLive(({ type, action, books }) => {
        if (type === OPENED ? waiting.length > 0 : action === 'covers' && books.some(id => waiting.includes(id))) {
            reload();
        }
    });
}

/**
 * The books of a list whose cover is not made yet, for useNewCovers()
 *
 * @param {{id: number, book_metadata: ?{cover: boolean, cover_url: ?string}}[]} books
 * @returns {number[]}
 */
export const withoutThumbnail = books => books
    .filter(({ book_metadata: metadata }) => metadata?.cover && metadata.cover_url === null)
    .map(({ id }) => id);

/**
 * A function that runs `fn` once, `delay` ms after its last call: adding ten books publishes ten updates, the list
 * reloads once.
 *
 * @param {() => void} fn read through a ref, so the latest one runs
 * @param {number} delay
 * @returns {() => void}
 */
export function useDebouncedCallback(fn, delay) {
    const latest = React.useRef(fn);
    latest.current = fn;
    const timer = React.useRef(null);
    React.useEffect(() => () => clearTimeout(timer.current), []);
    return React.useCallback(() => {
        clearTimeout(timer.current);
        timer.current = setTimeout(() => latest.current(), delay);
    }, [delay]);
}
