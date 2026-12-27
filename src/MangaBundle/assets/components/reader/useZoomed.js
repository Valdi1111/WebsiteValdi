import React from "react";

const subscribe = onChange => {
    window.visualViewport?.addEventListener('resize', onChange);
    return () => window.visualViewport?.removeEventListener('resize', onChange);
};

/**
 * Whether the page is zoomed in with two fingers. The zoom is the one of the browser: a finger then moves around the
 * page, and turns nothing.
 */
export default function useZoomed() {
    // A little more than 1, to allow for two fingers that go back to it
    return React.useSyncExternalStore(subscribe, () => window.visualViewport?.scale > 1.01);
}
