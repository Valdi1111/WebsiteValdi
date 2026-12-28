import React from "react";

/** Images loading at the same time, before the ones ahead of the page shown have to wait */
const AT_ONCE = 2;

/**
 * Which pages have their image now: the ones on the screen, then the ones around them, a few at a time, so that they
 * never slow down the page being waited for. A page that is in neither list loses its image: a volume is 250 MB.
 *
 * @param {number[]} shown the pages on the screen
 * @param {number[]} near the ones to load next, the first needed first
 * @param {(idle: boolean) => void} onIdle whether nothing is left to load
 * @returns {{loaded: Set<number>, withImage: Set<number>, onSettled: (page: number) => void}} `loaded` has every page
 *          whose image has loaded, or failed, since the part was opened
 */
export default function usePageLoader(shown, near, onIdle) {
    const [loaded, setLoaded] = React.useState(() => new Set());
    const started = React.useRef(new Set());

    const wanted = [...new Set([...shown, ...near])];
    const withImage = new Set(wanted.filter(page => shown.includes(page) || started.current.has(page) || loaded.has(page)));
    let loading = [...withImage].filter(page => !loaded.has(page)).length;
    for (const page of wanted) {
        if (loading >= AT_ONCE) {
            break;
        }
        if (!withImage.has(page)) {
            withImage.add(page);
            loading++;
        }
    }

    React.useEffect(() => {
        // An image that has begun to load goes on, also when the page shown changes
        started.current = withImage;
    });

    // Without a wanted page the place of the pages is not known yet
    const idle = wanted.length > 0 && wanted.every(page => loaded.has(page));
    React.useEffect(() => onIdle(idle), [idle]);

    const onSettled = React.useCallback(page => setLoaded(previous => (previous.has(page) ? previous : new Set(previous).add(page))), []);

    return { loaded, withImage, onSettled };
}
