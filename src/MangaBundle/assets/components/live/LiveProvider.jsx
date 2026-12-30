import useMercureSubscription from "@CoreBundle/components/mercure/useMercureSubscription";
import { useCurrentUser } from "@CoreBundle/components/user/CurrentUserContext";
import { CHANGES_TOPIC, OPERATIONS_TOPIC } from "@MangaBundle/components/live/liveTopics";
import useIsMangaAdmin from "@MangaBundle/components/useIsMangaAdmin";
import React from "react";

const LiveContext = React.createContext({ connected: false, subscribe: () => () => {} });
LiveContext.displayName = 'MangaLiveContext';

/** Told each time the connection opens, the first one too: what was published before it is lost, and has to be read */
export const OPENED = 'opened';

/**
 * The live updates of the manga (liveTopics.js), on one connection for all the components of a page: useLive() listens to
 * it. In the layouts, so that the reader has none.
 */
export default function LiveProvider({ children }) {
    const { user } = useCurrentUser();
    const isAdmin = useIsMangaAdmin();
    const [listeners] = React.useState(() => new Set());
    const tell = React.useCallback(update => listeners.forEach(listener => listener(update)), [listeners]);

    // Not before the user is known: with one topic more it would connect again
    const { connected } = useMercureSubscription(isAdmin ? [CHANGES_TOPIC, OPERATIONS_TOPIC] : CHANGES_TOPIC, tell, { enabled: user !== null });
    React.useEffect(() => {
        if (connected) {
            tell({ type: OPENED });
        }
    }, [connected, tell]);

    const subscribe = React.useCallback(listener => {
        listeners.add(listener);
        return () => {
            listeners.delete(listener);
        };
    }, [listeners]);
    const value = React.useMemo(() => ({ connected, subscribe }), [connected, subscribe]);

    return <LiveContext value={value}>{children}</LiveContext>;
}

/**
 * @param {(update: {type: string}) => void} listener gets every update, and OPENED; it can change at every render
 * @returns {boolean} whether the updates are coming: without them the page has to ask
 */
export function useLive(listener) {
    const { connected, subscribe } = React.useContext(LiveContext);
    const latest = React.useRef(listener);
    latest.current = listener;
    React.useEffect(() => subscribe(update => latest.current(update)), [subscribe]);
    return connected;
}

/**
 * Loads a page again when covers it is waiting for were made: until then they have no address (CoverUrlGenerator).
 *
 * @param {number[]} waiting the ids of the series of the page with a cover that is not there
 * @param {() => void} reload
 */
export function useNewCovers(waiting, reload) {
    useLive(({ type, series }) => {
        if (type === OPENED ? waiting.length > 0 : type === 'covers' && series.some(id => waiting.includes(id))) {
            reload();
        }
    });
}
