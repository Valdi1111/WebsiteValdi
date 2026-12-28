import { BOTTOM, HIDDEN, LEFT, LIGHT, NORMAL, RIGHT } from "@MangaBundle/utils/pageBlocks";
import { LEFT_TO_RIGHT, PAGES, RIGHT_TO_LEFT, STRIP } from "@MangaBundle/utils/readingModes";
import usePreference from "@MangaBundle/utils/usePreference";

/** What of the window a page is never larger than */
export const NO_LIMIT = 'none';
export const FIT_HEIGHT = 'height';
export const FIT_WIDTH = 'width';
export const FIT_BOTH = 'both';

/** Pixels of the vertical strip */
export const STRIP_WIDTH = { min: 400, max: 2000, initial: 800 };
/** Pixels of a page, for the limits it can have */
export const PAGE_LIMIT = { min: 200, max: 2000, initial: 1000 };

const toBoolean = stored => stored === 'true';
const oneOf = (...values) => stored => (values.includes(stored) ? stored : null);
const between = ({ min, max }) => stored => (stored >= min && stored <= max ? Number(stored) : null);

/**
 * How the reader shows the pages. Everything is kept in this browser: the strip or the pages, and the direction, for each
 * series; the shift of the pairs for each part; the rest for all of them.
 *
 * @param {?Object} part PartDetail, with the mode and the direction to use when the user chose nothing
 */
export default function useReaderSettings(part) {
    const { id, series, reading_mode: mode, reading_direction: way } = part ?? {};
    const [display, setDisplay] = usePreference(`manga.display.${series?.id}`, null, oneOf(PAGES, STRIP));
    const [direction, setDirection] = usePreference(`manga.direction.${series?.id}`, null, oneOf(RIGHT_TO_LEFT, LEFT_TO_RIGHT));
    const [twoPages, setTwoPages] = usePreference('manga.twoPages', true, toBoolean);
    const [shifted, setShifted] = usePreference(`manga.shifted.${id}`, false, toBoolean);
    const [stripWidth, setStripWidth] = usePreference('manga.verticalWidth', STRIP_WIDTH.initial, between(STRIP_WIDTH));

    const [fitTo, setFitTo] = usePreference('manga.fit.to', FIT_BOTH, oneOf(NO_LIMIT, FIT_HEIGHT, FIT_WIDTH, FIT_BOTH));
    // The pixels stay while their limit is off
    const [widthLimited, setWidthLimited] = usePreference('manga.fit.widthLimited', false, toBoolean);
    const [maxWidth, setMaxWidth] = usePreference('manga.fit.maxWidth', PAGE_LIMIT.initial, between(PAGE_LIMIT));
    const [heightLimited, setHeightLimited] = usePreference('manga.fit.heightLimited', false, toBoolean);
    const [maxHeight, setMaxHeight] = usePreference('manga.fit.maxHeight', PAGE_LIMIT.initial, between(PAGE_LIMIT));

    const [barStyle, setBarStyle] = usePreference('manga.bar.style', NORMAL, oneOf(NORMAL, LIGHT, HIDDEN));
    const [barPosition, setBarPosition] = usePreference('manga.bar.position', BOTTOM, oneOf(BOTTOM, LEFT, RIGHT));
    const [withNumber, setWithNumber] = usePreference('manga.bar.number', false, toBoolean);

    const automatic = { vertical: mode === STRIP, rtl: way === RIGHT_TO_LEFT };

    return {
        automatic,
        vertical: display === null ? automatic.vertical : display === STRIP,
        // In the strip it is only the one of the progress bar and of the buttons for the parts
        rtl: direction === null ? automatic.rtl : direction === RIGHT_TO_LEFT,
        isChosen: display !== null || direction !== null,
        // The automatic one is not kept as a choice: it follows the series when that changes
        setStrip: strip => setDisplay(strip === automatic.vertical ? null : strip ? STRIP : PAGES),
        setRtl: rtl => setDirection(rtl === automatic.rtl ? null : rtl ? RIGHT_TO_LEFT : LEFT_TO_RIGHT),
        reset: () => {
            setDisplay(null);
            setDirection(null);
        },
        twoPages,
        setTwoPages,
        shifted,
        setShifted: on => setShifted(on ? true : null),
        stripWidth,
        setStripWidth,
        /** ImageFit */
        fit: {
            width: fitTo === FIT_WIDTH || fitTo === FIT_BOTH,
            height: fitTo === FIT_HEIGHT || fitTo === FIT_BOTH,
            maxWidth: widthLimited ? maxWidth : null,
            maxHeight: heightLimited ? maxHeight : null,
        },
        fitTo,
        setFitTo,
        widthLimit: { on: widthLimited, setOn: setWidthLimited, pixels: maxWidth, setPixels: setMaxWidth },
        heightLimit: { on: heightLimited, setOn: setHeightLimited, pixels: maxHeight, setPixels: setMaxHeight },
        bar: { style: barStyle, position: barPosition, withNumber },
        setBar: { style: setBarStyle, position: setBarPosition, withNumber: setWithNumber },
    };
}
