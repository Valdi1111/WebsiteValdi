import React from "react";

/**
 * The size of an element, without its scrollbars. Known before the first paint.
 *
 * @param {React.RefObject<?HTMLElement>} ref
 * @returns {?{width: number, height: number}}
 */
export default function useElementSize(ref) {
    const [size, setSize] = React.useState(null);

    React.useLayoutEffect(() => {
        const element = ref.current;
        const measure = () => setSize(previous => {
            const { clientWidth: width, clientHeight: height } = element;
            return previous?.width === width && previous.height === height ? previous : { width, height };
        });
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(element);
        return () => observer.disconnect();
    }, [ref]);

    return size;
}
