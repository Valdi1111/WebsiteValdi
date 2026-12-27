import React from "react";

/**
 * A value that depends on the width of an element, kept up to date with a ResizeObserver: for the content of a drawer
 * the user can resize, where the breakpoints of the screen say nothing about the space there is.
 *
 * The component renders again only when the value changes, not at each pixel. The first measure is taken before the
 * first paint, so the content does not jump when it appears.
 *
 * @template T
 * @param {(width: number) => T} select the value for a width in pixels (0 until the element is measured); a function
 *        defined outside the component
 * @returns {[(element: ?HTMLElement) => (() => void)|undefined, T]} the ref to give to the element, and the value
 */
export default function useWidth(select) {
    const [value, setValue] = React.useState(() => select(0));

    const ref = React.useCallback(element => {
        if (!element) {
            return undefined;
        }
        const measure = () => setValue(select(element.clientWidth));
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(element);
        return () => observer.disconnect();
    }, [select]);

    return [ref, value];
}
