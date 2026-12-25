import React from "react";

/**
 * Whether a CSS media query matches now.
 *
 * @param {string} query
 * @returns {boolean}
 */
export default function useMediaQuery(query) {
    const subscribe = React.useCallback(onChange => {
        const media = window.matchMedia(query);
        media.addEventListener('change', onChange);
        return () => media.removeEventListener('change', onChange);
    }, [query]);

    return React.useSyncExternalStore(subscribe, () => window.matchMedia(query).matches);
}
