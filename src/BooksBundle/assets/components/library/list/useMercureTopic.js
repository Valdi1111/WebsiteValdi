import React from "react";

/**
 * Listens to the private Mercure updates of one topic (Model/Channel on the server) and calls `onUpdate` with each
 * parsed payload ({action, book}). The list route of the topic must have answered first: it sets the cookie that
 * authorizes the subscription, so pass `enabled` only once it has.
 *
 * The handler is read through a ref: it may change at every render (it sees the page's current search and filters)
 * without reconnecting.
 *
 * @param {?string} topic
 * @param {(payload: {action: string, book: Object}) => void} onUpdate
 * @param {boolean} [enabled]
 */
export default function useMercureTopic(topic, onUpdate, enabled = true) {
    const handler = React.useRef(onUpdate);
    handler.current = onUpdate;

    React.useEffect(() => {
        if (!topic || !enabled) {
            return;
        }
        const hub = new URL(MERCURE_HUB_URL, window.origin);
        hub.searchParams.append('topic', topic);
        const source = new EventSource(hub, { withCredentials: true });
        source.addEventListener('message', event => {
            try {
                handler.current(JSON.parse(event.data));
            } catch (e) {
                console.error("Invalid Mercure update", e);
            }
        });
        return () => source.close();
    }, [topic, enabled]);
}

/**
 * Topics of the library lists (the hub only checks them as identifiers: they keep the production host on dev too)
 */
export const TOPICS = {
    all: "https://books.valdi.ovh/library/all",
    notInShelves: "https://books.valdi.ovh/library/not-in-shelves",
    shelf: id => `https://books.valdi.ovh/library/shelves/${id}`,
};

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
