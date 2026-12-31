import useMercureSubscription from "@CoreBundle/components/mercure/useMercureSubscription";
import { useCurrentUser } from "@CoreBundle/components/user/CurrentUserContext";
import React from "react";

const LiveContext = React.createContext({ connected: false, subscribe: () => () => {} });
LiveContext.displayName = 'LiveContext';

/** Told each time the connection opens, the first one too: what was published before it is lost, and has to be read */
export const OPENED = 'opened';

/**
 * The live updates of a page, on one connection for all its components: useLive() listens to it. It is above PageLayout,
 * whose header shows the operations: around every page of the anime, and in the layouts of the other sites, where a page
 * outside of them, such as a reader, has none.
 *
 * @param {?string|string[]} topics of the Mercure hub; without any there is no connection
 * @param {React.ReactNode} children
 */
export default function LiveProvider({ topics, children }) {
    const { user } = useCurrentUser();
    const [listeners] = React.useState(() => new Set());
    const tell = React.useCallback(update => listeners.forEach(listener => listener(update)), [listeners]);

    // Not before the user is known: an admin has more topics, and it would connect again
    const { connected } = useMercureSubscription(topics, tell, { enabled: user !== null });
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
