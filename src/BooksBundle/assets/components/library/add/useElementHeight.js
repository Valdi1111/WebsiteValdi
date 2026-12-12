import React from "react";

/**
 * The height of an element, kept up to date with a ResizeObserver: for a virtual list that must be given its height
 * in pixels (the antd Tree with `virtual`), placed in a flex container that takes the space left.
 *
 * The ref is a callback ref with a cleanup (React 19), so it follows the element even when it is rendered later
 * than the component (after a loading state) or replaced.
 *
 * @returns {[(element: ?HTMLElement) => (() => void)|undefined, number]} the ref to give to the element, and its
 *          content height (0 until it is measured)
 */
export default function useElementHeight() {
    const [height, setHeight] = React.useState(0);

    const ref = React.useCallback(element => {
        if (!element) {
            return undefined;
        }
        const observer = new ResizeObserver(([entry]) => {
            setHeight(Math.floor(entry.contentRect.height));
        });
        observer.observe(element);
        return () => observer.disconnect();
    }, []);

    return [ref, height];
}
