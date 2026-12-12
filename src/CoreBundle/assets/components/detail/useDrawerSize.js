import { Grid } from "antd";
import React from "react";

const { useBreakpoint } = Grid;

/**
 * Size of a drawer on the right that the user can resize from its edge: the whole width on phones (not resizable),
 * otherwise the default size until the edge is dragged, then the dragged width (never wider than 95% of the screen).
 *
 * The antd drawer keeps its own dragged width, but its `size` prop wins over it: a drawer with a fixed `size` and
 * `resizable` shows the handle and stays as wide as before. So the dragged width comes back here through `onResize`
 * and goes into `size`. It is kept as long as the component that calls the hook stays mounted.
 *
 * @param {string} defaultSize CSS width before the first drag, e.g. "min(900px, 95vw)"
 * @returns {{isMobile: boolean, size: string, resizable: false|{onResize: (size: number) => void}}} `size` and
 *          `resizable` go to the Drawer as they are
 */
export default function useDrawerSize(defaultSize) {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;
    // Width dragged by the user (pixels); null until the first drag
    const [width, setWidth] = React.useState(null);

    return {
        isMobile,
        size: isMobile ? "100%" : width === null ? defaultSize : `min(${width}px, 95vw)`,
        resizable: isMobile ? false : { onResize: setWidth },
    };
}
