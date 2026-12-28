import { listenToTouches, WheelGestures } from "@BooksBundle/utils/pageTurns";
import PageImage from "@MangaBundle/components/reader/PageImage";
import usePageLoader from "@MangaBundle/components/reader/usePageLoader";
import { fitSpread } from "@MangaBundle/utils/pageLayout";
import { tapSide } from "@MangaBundle/utils/taps";
import useElementSize from "@MangaBundle/utils/useElementSize";
import React from "react";

/** The images loaded before they are needed */
const PAGES_AHEAD = 4;
/** A finger that moves sideways by this part of the window turns the page */
const SWIPE = 0.12;
/** Pixels before a movement of the finger has a direction */
const FIRST_MOVEMENT = 8;
/** Milliseconds without events after which a movement of the wheel is over */
const WHEEL_PAUSE = 150;
const SLIDE = { duration: 200, easing: 'ease-out' };

/**
 * The pages one at a time, or two side by side, with the end of the part after the last one.
 *
 * - Turns: the arrows, the space bar, a notch of the wheel, a tap or a click on a side, a swipe, which the pages follow.
 * - A page higher than the window (`fit`) is scrolled first: the space bar and the wheel turn at its end. One that is
 *   wider is moved with the finger, which then turns no page.
 * - The pages next to the one shown are already in place outside of the window, with their images.
 *
 * @param {Object} props
 * @param {React.Ref<{act: (action: string) => void}>} props.ref act() does what a key asks for (keyAction)
 * @param {{width: number, height: number}[]} props.sizes of the pages
 * @param {number[][]} props.spreads the pages shown together (toSpreads)
 * @param {number} props.page the page shown, from 1; one more than the last one: the end of the part
 * @param {(page: number) => void} props.onPage
 * @param {boolean} props.rtl the next page is on the left
 * @param {import("@MangaBundle/utils/pageLayout").ImageFit} props.fit
 * @param {boolean} props.zoomed see useZoomed
 * @param {(page: number) => string} props.pageUrl
 * @param {(page: number, size: {width: number, height: number}) => void} props.onSize
 * @param {React.ReactNode} props.end shown after the last page
 * @param {() => void} props.onEnd a turn after the end, with anything but the wheel
 * @param {() => void} props.onMiddle a tap in the middle
 * @param {() => void} props.onTurn a turn the user made on the pages, not with a button
 * @param {(idle: boolean) => void} props.onIdle see usePageLoader
 */
export default function PagedView({
    ref, sizes, spreads, page, onPage, rtl, fit, zoomed, pageUrl, onSize, end, onEnd, onMiddle, onTurn, onIdle,
}) {
    const area = React.useRef(null);
    const track = React.useRef(null);
    const size = useElementSize(area);

    const index = page > sizes.length ? spreads.length : spreads.findIndex(spread => spread.includes(page));

    const shown = spreads[index] ?? [];
    const last = shown.at(-1) ?? sizes.length;
    const near = [
        ...Array.from({ length: PAGES_AHEAD }, (_, key) => last + 1 + key).filter(number => number <= sizes.length),
        ...(spreads[index - 1] ?? []),
    ];
    const { withImage, onSettled } = usePageLoader(shown, near, onIdle);

    const boxesOf = spread => fitSpread(spread.map(number => sizes[number - 1]), size, fit);
    const wide = !fit.width && size !== null && shown.length > 0
        && boxesOf(shown).reduce((sum, { width }) => sum + width, 0) > size.width + 1;

    const turn = delta => {
        const target = index + delta;
        if (target > spreads.length) {
            onEnd();
            return false;
        }
        if (target < 0) {
            return false;
        }
        onPage(spreads[target]?.[0] ?? sizes.length + 1);
        return true;
    };

    /** The page shown, when it is higher than the window */
    const scroller = () => {
        const panel = track.current.querySelector('[data-shown]');
        return panel.scrollHeight > panel.clientHeight + 1 ? panel : null;
    };
    const atEdge = direction => {
        const panel = scroller();
        return !panel || (direction < 0 ? panel.scrollTop < 1 : panel.scrollTop + panel.clientHeight > panel.scrollHeight - 1);
    };

    const act = action => {
        const down = action === 'down' || action === 'next';
        switch (action) {
            case 'left':
            case 'right':
                return turn((action === 'left') === rtl ? 1 : -1);
            case 'start':
                return onPage(1);
            case 'end':
                return onPage(spreads.at(-1)[0]);
            case 'up':
            case 'down':
                if (scroller()) {
                    return scroller().scrollBy({ top: down ? 120 : -120, behavior: 'smooth' });
                }
                return turn(down ? 1 : -1);
            default:
                if (!atEdge(down ? 1 : -1)) {
                    return scroller().scrollBy({ top: (down ? 0.9 : -0.9) * size.height, behavior: 'smooth' });
                }
                return turn(down ? 1 : -1);
        }
    };
    React.useImperativeHandle(ref, () => ({ act }));

    // Where the pages were when the finger left them: they slide from there to their place
    const slideFrom = React.useRef(0);
    const slide = () => {
        const from = slideFrom.current;
        slideFrom.current = 0;
        track.current.style.transform = '';
        if (from !== 0 && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            track.current.animate([{ transform: `translateX(${from}px)` }, { transform: 'none' }], SLIDE);
        }
    };
    React.useLayoutEffect(slide, [index]);

    // Another page starts from its top, and from the side it is read from
    React.useLayoutEffect(() => {
        const panel = track.current.querySelector('[data-shown]');
        panel?.scrollTo(rtl ? panel.scrollWidth : 0, 0);
    }, [index, wide, rtl]);

    // The listeners stay the same and see the last render
    const latest = React.useRef(null);
    latest.current = { ended: index === spreads.length, turn, act, scroller, atEdge, slide, rtl, size, zoomed, wide, onMiddle, onTurn };

    React.useEffect(() => {
        const element = area.current;
        const now = () => latest.current;

        // A page higher than the window is scrolled to its end, and turned by another movement
        let lastWheel = -Infinity;
        let fromEdge = false;
        const wheel = new WheelGestures(direction => {
            fromEdge = false;
            now().onTurn();
            // A long movement stops at the end of the part
            if (direction < 0 || !now().ended) {
                now().turn(direction);
            }
        }, () => true);
        const onWheel = event => {
            const time = performance.now();
            if (time - lastWheel > WHEEL_PAUSE) {
                fromEdge = now().atEdge(Math.sign(event.deltaY));
            }
            lastWheel = time;
            if (fromEdge || !now().scroller()) {
                wheel.handle(event, false);
            }
        };

        // The pages follow a finger that goes sideways
        let drag = null;
        const onTouchStart = ({ touches }) => {
            drag = touches.length === 1 && !now().zoomed && !now().wide ? { x: touches[0].clientX, y: touches[0].clientY, moving: false } : null;
            track.current.style.transform = '';
        };
        const onTouchMove = ({ touches: [touch] }) => {
            if (!drag) {
                return;
            }
            const [dx, dy] = [touch.clientX - drag.x, touch.clientY - drag.y];
            drag.moving ||= Math.abs(dx) > FIRST_MOVEMENT && Math.abs(dx) > Math.abs(dy);
            if (drag.moving) {
                drag.dx = dx;
                track.current.style.transform = `translateX(${dx}px)`;
            }
        };
        const onTouchEnd = ({ dx: moved }) => {
            if (!drag?.moving) {
                return;
            }
            const { dx } = drag;
            const { width } = now().size;
            drag = null;
            // Not a touch the browser has taken over
            const turns = moved !== 0 && Math.abs(dx) > SWIPE * width;
            slideFrom.current = dx - Math.sign(dx) * width;
            if (turns && now().turn((dx > 0) === now().rtl ? 1 : -1)) {
                now().onTurn();
            } else {
                slideFrom.current = dx;
                now().slide();
            }
        };
        const stopTouches = listenToTouches(element, {
            onStart: () => false,
            onEnd: onTouchEnd,
            takesTap: () => !now().zoomed,
            onTap: x => {
                const side = tapSide(x, window.innerWidth, element.getBoundingClientRect());
                if (side === 'middle') {
                    now().onMiddle();
                } else {
                    now().act(side);
                    now().onTurn();
                }
            },
        });

        element.addEventListener('wheel', onWheel, { passive: false });
        element.addEventListener('touchstart', onTouchStart, { passive: true });
        element.addEventListener('touchmove', onTouchMove, { passive: true });
        return () => {
            stopTouches();
            element.removeEventListener('wheel', onWheel);
            element.removeEventListener('touchstart', onTouchStart);
            element.removeEventListener('touchmove', onTouchMove);
        };
    }, []);

    const panel = (key, position, content) => <div
        key={key}
        className="manga-panel"
        data-shown={position === index ? '' : undefined}
        style={{
            left: `${(position - index) * (rtl ? -100 : 100)}%`,
            // The ones that only load
            visibility: Math.abs(position - index) > 1 ? 'hidden' : undefined,
            overflowX: fit.width ? 'hidden' : 'auto',
            overflowY: fit.height ? 'hidden' : 'auto',
        }}
    >
        {content}
    </div>;

    return <div
        ref={area}
        className="manga-paged"
        // At its own size only what turns no page is left to the browser
        style={{ touchAction: zoomed || wide ? 'auto' : fit.height ? 'pinch-zoom' : 'pan-y pinch-zoom' }}
    >
        <div ref={track} className="manga-track">
            {size && spreads.map((spread, position) => (position === index || spread.some(number => near.includes(number))) && panel(
                spread[0],
                position,
                <div className="manga-spread is-pages" style={{ flexDirection: rtl ? 'row-reverse' : 'row' }}>
                    {boxesOf(spread).map((box, key) => <PageImage
                        key={spread[key]}
                        page={spread[key]}
                        src={pageUrl(spread[key])}
                        withImage={withImage.has(spread[key])}
                        onSettled={onSettled}
                        onSize={onSize}
                        width={box.width}
                        height={box.height}
                    />)}
                </div>,
            ))}
            {size && index >= spreads.length - 1 && panel('end', spreads.length, <div className="manga-spread">{end}</div>)}
        </div>
    </div>;
}
