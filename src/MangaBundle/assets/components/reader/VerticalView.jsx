import { listenToTouches } from "@BooksBundle/utils/pageTurns";
import PageImage from "@MangaBundle/components/reader/PageImage";
import usePageLoader from "@MangaBundle/components/reader/usePageLoader";
import { toTops } from "@MangaBundle/utils/pageLayout";
import useElementSize from "@MangaBundle/utils/useElementSize";
import React from "react";

/** The images loaded before they are needed: at least these pages, and two windows */
const PAGES_AHEAD = 3;
const WINDOWS_AHEAD = 2;
/** Milliseconds without scrolling after which the place is told */
const SETTLED = 200;

/**
 * The pages one under the other, without gaps, scrolled by the browser: the manhwa. The end of the part comes after
 * the last one.
 *
 * - Each page has its place before its image loads. When the places change (another width, a size that was not known),
 *   what is at the top of the window stays there.
 * - The page shown is the one in the middle of the window. The place saved is what is at its top: opened again and
 *   again, the part does not move.
 *
 * @param {Object} props
 * @param {React.Ref<{act: (action: string) => void, goTo: (page: number) => void}>} props.ref act() does what a key asks
 *        for (keyAction)
 * @param {{width: number, height: number}[]} props.sizes of the pages
 * @param {{page: number, offset: number}} props.start the place to open at
 * @param {(place: {page: number, at: {page: number, offset: number}, atEnd: boolean}) => void} props.onPlace while
 *        scrolling: the page shown, the place to save, and whether the end of the last page is on the screen
 * @param {number} props.width of the column, at most (px)
 * @param {boolean} props.zoomed see useZoomed
 * @param {(page: number) => string} props.pageUrl
 * @param {(page: number, size: {width: number, height: number}) => void} props.onSize
 * @param {React.ReactNode} props.end shown after the last page
 * @param {() => void} props.onMiddle a tap
 * @param {() => void} props.onTurn the user scrolls, not with a button
 */
export default function VerticalView({
    ref, sizes, start, onPlace, width: widest, zoomed, pageUrl, onSize, end, onMiddle, onTurn,
}) {
    const scroller = React.useRef(null);
    const size = useElementSize(scroller);
    const width = Math.min(size?.width ?? 0, widest);
    const tops = React.useMemo(() => toTops(sizes, width), [sizes, width]);
    const heightOf = page => Math.max(1, tops[page] - tops[page - 1]);

    const [scrollTop, setScrollTop] = React.useState(0);
    const height = size?.height ?? 0;
    const pagesBetween = (from, to) => sizes.map((_, key) => key + 1).filter(page => tops[page] > from && tops[page - 1] < to);
    const shown = pagesBetween(scrollTop, scrollTop + height);
    const last = shown.at(-1) ?? sizes.length;
    const near = [
        ...Array.from({ length: PAGES_AHEAD }, (_, key) => last + 1 + key).filter(page => page <= sizes.length),
        ...pagesBetween(scrollTop + height, scrollTop + (1 + WINDOWS_AHEAD) * height),
        ...pagesBetween(scrollTop - height, scrollTop),
    ];
    const { loaded, withImage, onSettled } = usePageLoader(shown, near);

    // What is at the top of the window
    const anchor = React.useRef(start);
    const told = React.useRef(null);
    const timer = React.useRef(null);

    const pageAt = y => Math.max(1, Math.min(tops.findLastIndex(top => top <= y) + 1, sizes.length));
    const inTheMiddle = () => {
        const { scrollTop: top, clientHeight } = scroller.current;
        return pageAt(top <= 0 ? 0 : top + clientHeight / 2);
    };

    const tell = () => {
        const { scrollTop: top, clientHeight } = scroller.current;
        told.current = inTheMiddle();
        onPlace({
            page: told.current,
            at: anchor.current,
            atEnd: top + clientHeight >= tops.at(-1) - 1 && loaded.has(sizes.length),
        });
    };

    const look = () => {
        const { scrollTop: top } = scroller.current;
        const page = pageAt(top);
        anchor.current = { page, offset: Math.max(0, Math.min((top - tops[page - 1]) / heightOf(page), 1)) };
        setScrollTop(top);
        clearTimeout(timer.current);
        if (inTheMiddle() !== told.current) {
            tell();
        } else {
            timer.current = setTimeout(() => latest.current.tell(), SETTLED);
        }
    };

    const scrollTo = top => {
        scroller.current.scrollTop = top;
        look();
    };

    // The first place, and the same one after a change of the layout
    React.useLayoutEffect(() => {
        if (width > 0) {
            const { page, offset } = anchor.current;
            scrollTo(tops[page - 1] + offset * heightOf(page));
        }
    }, [tops, height]);

    // The last image may load after the last movement
    React.useEffect(() => {
        if (width > 0) {
            tell();
        }
    }, [loaded.has(sizes.length)]);

    React.useEffect(() => () => clearTimeout(timer.current), []);

    React.useImperativeHandle(ref, () => ({
        act: action => {
            const by = top => scroller.current.scrollBy({ top, behavior: 'smooth' });
            switch (action) {
                case 'start':
                    return scrollTo(0);
                case 'end':
                    return scrollTo(tops.at(-1) - height);
                case 'up':
                    return by(-120);
                case 'down':
                    return by(120);
                default:
                    return by((action === 'left' || action === 'previous' ? -0.9 : 0.9) * height);
            }
        },
        // At the top of the window, or in the middle when it would not reach it: the page in the middle is the one shown
        goTo: page => scrollTo(tops[page - 1] + (heightOf(page) > height / 2 ? 0 : (heightOf(page) - height) / 2)),
    }));

    // The listeners stay the same and see the last render
    const latest = React.useRef(null);
    latest.current = { tell, zoomed, onMiddle, onTurn };

    React.useEffect(() => {
        const element = scroller.current;
        const stopTouches = listenToTouches(element, {
            onStart: () => false,
            onEnd: ({ still }) => still || latest.current.onTurn(),
            takesTap: () => !latest.current.zoomed,
            onTap: () => latest.current.onMiddle(),
        });
        const onWheel = () => latest.current.onTurn();
        element.addEventListener('wheel', onWheel, { passive: true });
        return () => {
            stopTouches();
            element.removeEventListener('wheel', onWheel);
        };
    }, []);

    return <div ref={scroller} className="manga-vertical" onScroll={look}>
        <div className="manga-strip" style={{ width, height: tops.at(-1) }}>
            {[...withImage].sort((a, b) => a - b).map(page => <PageImage
                key={page}
                page={page}
                src={pageUrl(page)}
                withImage
                onSettled={onSettled}
                onSize={onSize}
                top={tops[page - 1]}
                width={width}
                // One pixel under the next page: on a screen whose pixels are not whole ones the background would show
                height={heightOf(page) + (page < sizes.length ? 1 : 0)}
            />)}
        </div>
        <div className="manga-vertical-end">{end}</div>
    </div>;
}
