import { toggleFullscreen } from "@BooksBundle/components/books/BookFullscreen";
import useMediaQuery from "@BooksBundle/components/books/useMediaQuery";
import { keyAction } from "@BooksBundle/utils/pageTurns";
import { errorDetail } from "@CoreBundle/api-utils";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import PageBlocks from "@MangaBundle/components/reader/PageBlocks";
import PagedView from "@MangaBundle/components/reader/PagedView";
import PartEnd from "@MangaBundle/components/reader/PartEnd";
import { ReaderFooter, ReaderHeader } from "@MangaBundle/components/reader/ReaderBars";
import ReaderPanel, { PANEL_WIDTH } from "@MangaBundle/components/reader/ReaderPanel";
import ReaderSettings, { SettingsFields, VERTICAL_WIDTH } from "@MangaBundle/components/reader/ReaderSettings";
import useNextPart from "@MangaBundle/components/reader/useNextPart";
import useSavedProgress from "@MangaBundle/components/reader/useSavedProgress";
import useZoomed from "@MangaBundle/components/reader/useZoomed";
import VerticalView from "@MangaBundle/components/reader/VerticalView";
import { knownSizes, toSpreads } from "@MangaBundle/utils/pageLayout";
import { checkPart, toReading, topOf } from "@MangaBundle/utils/place";
import { isNearEnd } from "@MangaBundle/utils/preload";
import { AUTOMATIC, READING_MODE_LABELS, RIGHT_TO_LEFT, VERTICAL } from "@MangaBundle/utils/readingModes";
import { createDoubleTap } from "@MangaBundle/utils/taps";
import usePreference from "@MangaBundle/utils/usePreference";
import { Button, Flex, Layout, Result, Spin } from "antd";
import { useNavigate, useParams } from "react-router";
import React from "react";
import "@MangaBundle/components/reader/Reader.css";

/** Pixels for the pages where two of them side by side are still large enough to be read */
const TWO_PAGES_WIDTH = 1000;
/** A touch screen has the bars also when it is wide: a tablet, a phone on its side */
const TOUCH_SCREEN = '(pointer: coarse)';

/** A phone gets smaller pages, for its data and its memory */
const isPhone = () => Math.min(window.screen.width, window.screen.height) < 600;

/** Milliseconds before each new try to check a part that is already open */
const CHECK_PAUSES = [3000, 6000, 12000];

/** Not the same pixels: a page made smaller for a phone moves nothing */
const isSameShape = (a, b) => Math.abs(a.width * b.height / (a.height * b.width) - 1) < 0.001;

const toBoolean = stored => stored === 'true';
const toMode = stored => (stored in READING_MODE_LABELS ? stored : null);
const toWidth = stored => (stored >= VERTICAL_WIDTH.min && stored <= VERTICAL_WIDTH.max ? Number(stored) : null);

/**
 * The reader of a volume or a chapter (`/libraries/:libraryId/parts/:partId`): one page at a time, two side by side, or
 * the continuous scroll (README §6.4).
 *
 * - A phone has two bars over the pages, a desktop a panel on the right, over the pages or next to them (pinned), and a
 *   line of blocks at the bottom. The bars and the panel show when a part opens, until the first turn; then a tap in the
 *   middle shows and hides them.
 * - The place is saved while reading (useSavedProgress), with the part as finished once its last page is shown.
 * - The next part is asked for near the end (useNextPart), and opens without waiting.
 */
export default function ReaderPage() {
    const { partId } = useParams();
    const { paths } = useLibrary();
    const api = useBackendApi();
    const navigate = useNavigate();
    /** @type {[?import("@MangaBundle/utils/place").Reading, Function]} */
    const [reading, setReading] = React.useState(null);
    const [error, setError] = React.useState(null);
    const [attempt, setAttempt] = React.useState(0);
    const [barsShown, setBarsShown] = React.useState(true);
    // The part whose wanted images have all loaded
    const [idlePart, setIdlePart] = React.useState(null);
    const view = React.useRef(null);

    const { part = null, place } = reading ?? {};
    const sizes = React.useMemo(() => knownSizes(reading?.sizes ?? []), [reading?.sizes]);
    const count = sizes.length;

    // While another part loads, the panel goes on with the one before it
    const lastPart = React.useRef(null);
    lastPart.current = part ?? lastPart.current;
    const { series, automatic_mode: proposedMode } = lastPart.current ?? {};

    const isSmall = useIsMobile();
    const isTouch = useMediaQuery(TOUCH_SCREEN);
    const withPanel = !isSmall && !isTouch;
    const [pinned, setPinned] = usePreference('manga.panelPinned', false, toBoolean);
    const panelRoom = withPanel && pinned ? PANEL_WIDTH : 0;

    const [choice, setChoice] = usePreference(`manga.readingMode.${series?.id}`, AUTOMATIC, toMode);
    const [fitWidth, setFitWidth] = usePreference('manga.fitWidth', false, toBoolean);
    const [twoPages, setTwoPages] = usePreference('manga.twoPages', true, toBoolean);
    const [verticalWidth, setVerticalWidth] = usePreference('manga.verticalWidth', VERTICAL_WIDTH.default, toWidth);
    const automaticMode = !series || series.reading_mode === AUTOMATIC ? proposedMode : series.reading_mode;
    const mode = choice === AUTOMATIC ? automaticMode : choice;
    const vertical = mode === VERTICAL;
    const rtl = mode === RIGHT_TO_LEFT;

    const double = useMediaQuery(`(orientation: landscape) and (min-width: ${TWO_PAGES_WIDTH + panelRoom}px)`) && twoPages;
    const spreads = React.useMemo(() => toSpreads(sizes, double), [sizes, double]);
    const blocks = React.useMemo(() => (vertical ? sizes.map((_, key) => [key + 1]) : spreads), [vertical, sizes, spreads]);
    const zoomed = useZoomed();

    const page = Math.min(place?.page ?? 1, count);
    const shown = blocks.find(block => block.includes(page)) ?? [page];
    const finished = vertical ? Boolean(place?.atEnd) : shown.includes(count);
    const atStart = shown[0] <= 1 && !(vertical && place?.at.offset > 0);
    // The offset is the one of the vertical mode: it stays while the page does
    const at = vertical || place?.at.page === shown[0] ? place?.at : { page: shown[0], offset: 0 };
    useSavedProgress(reading?.checked ? part.id : null, { ...(finished ? { page: count, offset: 0 } : at), finished });

    const setPlace = React.useCallback(next => setReading(current => current && { ...current, place: next }), []);
    const setPage = React.useCallback(next => setPlace(topOf(next)), [setPlace]);
    const onSize = React.useCallback((number, size) => setReading(current => {
        const known = current?.sizes[number - 1];
        return !known || isSameShape(known, size)
            ? current
            : { ...current, sizes: current.sizes.with(number - 1, size) };
    }), []);
    const urlOf = React.useCallback(({ id, version }, number) => api.pageUrl(id, number, version, isPhone()), [api]);
    const pageUrl = React.useCallback(number => urlOf(part, number), [urlOf, part?.id, part?.version]);

    const takeNext = useNextPart(part?.next?.id ?? null, part !== null && idlePart === part.id && isNearEnd(shown.at(-1), count), urlOf);

    React.useEffect(() => {
        let active = true;
        let timer = null;
        const ready = takeNext(partId);
        setReading(ready && toReading(ready, false));
        setError(null);
        setBarsShown(true);
        // Also for a part that is ready: its place may have been saved meanwhile
        const ask = ([pause, ...pauses]) => api.getPart(partId).then(
            ({ data }) => active && setReading(current => (current ? checkPart(current, data) : toReading(data, true))),
            err => {
                if (!active) {
                    return;
                }
                if (!ready || err.response?.status === 404) {
                    setReading(null);
                    setError(errorDetail(err));
                } else if (pause) {
                    timer = setTimeout(() => ask(pauses), pause);
                } else {
                    // Without an answer the place is saved all the same: else what is read from here on would be lost
                    setReading(current => current && { ...current, checked: true });
                }
            },
        );
        ask(CHECK_PAUSES);
        return () => {
            active = false;
            clearTimeout(timer);
        };
    }, [api, partId, attempt, takeNext]);

    const hideBars = React.useCallback(() => setBarsShown(false), []);
    const toggleBars = () => setBarsShown(current => !current);
    const [isDoubleTap] = React.useState(createDoubleTap);
    const onMiddle = () => {
        // Twice in a double tap: the bars are then as before
        toggleBars();
        if (isDoubleTap(performance.now())) {
            toggleFullscreen();
        }
    };

    const act = action => view.current.act(action);
    const goTo = number => (vertical ? view.current.goTo(number) : setPage(number));
    const toStart = () => act('start');

    React.useEffect(() => {
        const onKeyDown = event => {
            const action = keyAction(event);
            if (action !== null && view.current) {
                event.preventDefault();
                view.current.act(action);
                hideBars();
            }
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [hideBars]);

    // The other pages have no button to leave the full screen
    React.useEffect(() => () => {
        if (document.fullscreenElement) {
            document.exitFullscreen().catch(e => console.debug("Could not leave the full screen:", e));
        }
    }, []);

    let content;
    if (error) {
        content = <Flex align="center" justify="center" style={{ height: '100%' }}>
            <Result
                status="warning"
                title="This part cannot be read"
                subTitle={error}
                extra={[
                    <Button key="retry" type="primary" onClick={() => setAttempt(number => number + 1)}>Try again</Button>,
                    <Button key="library" onClick={() => navigate(paths.library)}>Back to the library</Button>,
                ]}
            />
        </Flex>;
    } else if (!part) {
        content = <Flex align="center" justify="center" style={{ height: '100%' }}><Spin size="large"/></Flex>;
    } else {
        const View = vertical ? VerticalView : PagedView;
        content = <View
            key={`${part.id}-${reading.opening}`}
            ref={view}
            sizes={sizes}
            zoomed={zoomed}
            pageUrl={pageUrl}
            onSize={onSize}
            end={<PartEnd part={part} onStart={toStart}/>}
            onMiddle={onMiddle}
            onTurn={hideBars}
            onIdle={idle => setIdlePart(idle ? part.id : null)}
            {...(vertical ? {
                start: { ...place.at, page: Math.min(place.at.page, count) },
                onPlace: setPlace,
                width: verticalWidth,
                // The panel opens from the middle only
                onSide: withPanel ? () => {} : toggleBars,
            } : {
                spreads,
                page: place.page,
                onPage: setPage,
                rtl,
                fitWidth,
                onEnd: () => part.next && navigate(paths.part(part.next.id), { replace: true }),
            })}
        />;
    }

    const settings = series && <SettingsFields
        choice={choice}
        mode={mode}
        automaticMode={automaticMode}
        setChoice={setChoice}
        fitWidth={fitWidth}
        setFitWidth={setFitWidth}
        twoPages={twoPages}
        setTwoPages={setTwoPages}
        verticalWidth={verticalWidth}
        setVerticalWidth={setVerticalWidth}
    />;

    return <Layout className="viewport-height" style={{ position: 'relative', overflow: 'hidden' }}>
        <title>{part ? `${part.label} - ${part.series.title}` : 'Manga'}</title>
        <div className="manga-pages" style={{ right: panelRoom }}>
            {content}
            {part && withPanel && <PageBlocks key={part.id} blocks={blocks} shown={shown} count={count} rtl={rtl} goTo={goTo}/>}
        </div>
        {withPanel
            ? <ReaderPanel
                part={lastPart.current}
                partId={Number(partId)}
                blocks={blocks}
                shown={shown}
                count={count}
                rtl={rtl}
                vertical={vertical}
                hidden={!pinned && (!barsShown || !series)}
                pinned={pinned}
                onPin={next => {
                    setPinned(next);
                    setBarsShown(true);
                }}
                onClose={() => {
                    setPinned(false);
                    hideBars();
                }}
                atStart={atStart}
                onStart={toStart}
                act={act}
                goTo={goTo}
                settings={settings}
            />
            : <>
                <ReaderHeader
                    part={part}
                    hidden={Boolean(part) && !barsShown}
                    settings={part && <ReaderSettings>{settings}</ReaderSettings>}
                />
                {part && <ReaderFooter
                    part={part}
                    shown={shown}
                    count={count}
                    rtl={rtl}
                    hidden={!barsShown}
                    atStart={atStart}
                    goTo={goTo}
                    onStart={toStart}
                />}
            </>}
    </Layout>;
}
