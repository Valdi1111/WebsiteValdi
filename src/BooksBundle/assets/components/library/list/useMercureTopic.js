import useMercureSubscription from "@CoreBundle/components/mercure/useMercureSubscription";
import React from "react";

/**
 * Listens to the private Mercure updates of one topic of the library (Model/Channel on the server) and calls
 * `onUpdate` with each parsed payload ({action, book}). A thin wrapper of the CoreBundle useMercureSubscription, which
 * documents the connection in detail: the cookie that authorizes the subscription is set by the page load and renewed
 * by the hook itself, so nothing has to be loaded first; a refused connection is renewed and recreated.
 *
 * `enabled` is a plain switch (the callers turn it on once their list is shown). `onReconnect` runs when the stream
 * opens again after a drop or a refusal: updates may have been missed meanwhile, so the callers reload their list.
 *
 * The handlers are read through refs: they may change at every render (they see the page's current search and
 * filters) without reconnecting.
 *
 * @param {?string} topic nothing is opened without one
 * @param {(payload: {action: string, book: Object}) => void} onUpdate
 * @param {boolean} [enabled]
 * @param {() => void} [onReconnect]
 * @returns {{connected: boolean}}
 */
export default function useMercureTopic(topic, onUpdate, enabled = true, onReconnect = undefined) {
    return useMercureSubscription(topic, onUpdate, { enabled, onReconnect });
}

/**
 * Topics of the lists of a library, the same as Model/Channel on the server (the hub only checks them as identifiers:
 * they keep the production host on dev too)
 *
 * @param {number} libraryId
 * @returns {{all: string, notInShelves: string, shelf: (shelfId: number|string) => string}}
 */
export const libraryTopics = libraryId => ({
    all: `https://books.valdi.ovh/libraries/${libraryId}/all`,
    notInShelves: `https://books.valdi.ovh/libraries/${libraryId}/not-in-shelves`,
    shelf: shelfId => `https://books.valdi.ovh/libraries/${libraryId}/shelves/${shelfId}`,
});

/** The book updates that change a list */
export const BOOK_ACTIONS = ['book:add', 'book:recreate', 'book:remove'];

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
