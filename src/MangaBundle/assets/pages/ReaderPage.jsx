import useMediaQuery from "@BooksBundle/components/books/useMediaQuery";
import { keyAction } from "@BooksBundle/utils/pageTurns";
import { errorDetail } from "@CoreBundle/api-utils";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import PagedView from "@MangaBundle/components/reader/PagedView";
import PartEnd from "@MangaBundle/components/reader/PartEnd";
import { ReaderFooter, ReaderHeader } from "@MangaBundle/components/reader/ReaderBars";
import ReaderSettings, { VERTICAL_WIDTH } from "@MangaBundle/components/reader/ReaderSettings";
import useSavedProgress from "@MangaBundle/components/reader/useSavedProgress";
import useZoomed from "@MangaBundle/components/reader/useZoomed";
import VerticalView from "@MangaBundle/components/reader/VerticalView";
import { knownSizes, toSpreads } from "@MangaBundle/utils/pageLayout";
import { AUTOMATIC, READING_MODE_LABELS, RIGHT_TO_LEFT, VERTICAL } from "@MangaBundle/utils/readingModes";
import usePreference from "@MangaBundle/utils/usePreference";
import { Button, Flex, Layout, Result, Spin } from "antd";
import { useNavigate, useParams } from "react-router";
import React from "react";
import "@MangaBundle/components/reader/Reader.css";

/** Where two pages side by side are still large enough to be read */
const WIDE_WINDOW = '(orientation: landscape) and (min-width: 1000px)';

/** A phone gets smaller pages, for its data and its memory */
const isPhone = () => Math.min(window.screen.width, window.screen.height) < 600;

/** Not the same pixels: a page made smaller for a phone moves nothing */
const isSameShape = (a, b) => Math.abs(a.width * b.height / (a.height * b.width) - 1) < 0.001;

const toBoolean = stored => stored === 'true';
const toMode = stored => (stored in READING_MODE_LABELS ? stored : null);
const toWidth = stored => (stored >= VERTICAL_WIDTH.min && stored <= VERTICAL_WIDTH.max ? Number(stored) : null);

/**
 * @typedef {Object} Place
 * @property {number} page the page shown; one more than the last one is the end of the part
 * @property {{page: number, offset: number}} at what is saved: a page, and how much of it is above the window
 * @property {boolean} [atEnd] in the vertical mode, the end of the last page is on the screen
 */

/** @returns {Place} */
const topOf = page => ({ page, at: { page, offset: 0 } });

/**
 * Where to open a part: at the place saved, or from the start when it was read to its end.
 *
 * @param {Object} part PartDetail
 * @returns {Place}
 */
function startOf({ progress, page_count: count }) {
    if (!progress || (progress.finished && progress.page >= count)) {
        return topOf(1);
    }
    const page = Math.min(progress.page, count);
    return { page, at: { page, offset: progress.offset } };
}

/**
 * The reader of a volume or a chapter (`/libraries/:libraryId/parts/:partId`): one page at a time, two side by side, or
 * the continuous scroll (README §6.3).
 *
 * - The bars are over the pages. They show when a part opens, until the first turn; then a tap in the middle shows and
 *   hides them.
 * - The place is saved while reading (useSavedProgress), with the part as finished once its last page is shown.
 */
export default function ReaderPage() {
    const { partId } = useParams();
    const { paths } = useLibrary();
    const api = useBackendApi();
    const navigate = useNavigate();
    // The part, the sizes of its pages as they are known now, and the place in it
    const [reading, setReading] = React.useState(null);
    const [error, setError] = React.useState(null);
    const [attempt, setAttempt] = React.useState(0);
    const [barsShown, setBarsShown] = React.useState(true);
    const view = React.useRef(null);

    React.useEffect(() => {
        let active = true;
        setReading(null);
        setError(null);
        setBarsShown(true);
        api.getPart(partId).then(
            ({ data: part }) => active && setReading({ part, sizes: part.pages, place: startOf(part) }),
            err => active && setError(errorDetail(err)),
        );
        return () => {
            active = false;
        };
    }, [api, partId, attempt]);

    const { part = null, place } = reading ?? {};
    const sizes = React.useMemo(() => knownSizes(reading?.sizes ?? []), [reading?.sizes]);
    const count = sizes.length;

    const [choice, setChoice] = usePreference(`manga.readingMode.${part?.series.id}`, AUTOMATIC, toMode);
    const [fitWidth, setFitWidth] = usePreference('manga.fitWidth', false, toBoolean);
    const [twoPages, setTwoPages] = usePreference('manga.twoPages', true, toBoolean);
    const [verticalWidth, setVerticalWidth] = usePreference('manga.verticalWidth', VERTICAL_WIDTH.default, toWidth);
    const automaticMode = !part || part.series.reading_mode === AUTOMATIC ? part?.automatic_mode : part.series.reading_mode;
    const mode = choice === AUTOMATIC ? automaticMode : choice;
    const vertical = mode === VERTICAL;

    const double = useMediaQuery(WIDE_WINDOW) && twoPages;
    const spreads = React.useMemo(() => toSpreads(sizes, double), [sizes, double]);
    const zoomed = useZoomed();

    const page = Math.min(place?.page ?? 1, count);
    const shown = vertical ? [page] : spreads.find(spread => spread.includes(page)) ?? [page];
    const finished = vertical ? Boolean(place?.atEnd) : shown.includes(count);
    // The offset is the one of the vertical mode: it stays while the page does
    const at = vertical || place?.at.page === shown[0] ? place?.at : { page: shown[0], offset: 0 };
    useSavedProgress(part?.id ?? null, { ...(finished ? { page: count, offset: 0 } : at), finished });

    const setPlace = React.useCallback(next => setReading(current => current && { ...current, place: next }), []);
    const setPage = React.useCallback(next => setPlace(topOf(next)), [setPlace]);
    const onSize = React.useCallback((number, size) => setReading(current => {
        const known = current?.sizes[number - 1];
        return !known || isSameShape(known, size)
            ? current
            : { ...current, sizes: current.sizes.with(number - 1, size) };
    }), []);
    const pageUrl = React.useCallback(number => api.pageUrl(part.id, number, part.version, isPhone()), [api, part?.id, part?.version]);
    const hideBars = React.useCallback(() => setBarsShown(false), []);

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
            key={part.id}
            ref={view}
            sizes={sizes}
            zoomed={zoomed}
            pageUrl={pageUrl}
            onSize={onSize}
            end={<PartEnd part={part}/>}
            onMiddle={() => setBarsShown(current => !current)}
            onTurn={hideBars}
            {...(vertical ? {
                start: { ...place.at, page: Math.min(place.at.page, count) },
                onPlace: setPlace,
                width: verticalWidth,
            } : {
                spreads,
                page: place.page,
                onPage: setPage,
                rtl: mode === RIGHT_TO_LEFT,
                fitWidth,
                onEnd: () => part.next && navigate(paths.part(part.next.id), { replace: true }),
            })}
        />;
    }

    return <Layout className="viewport-height" style={{ position: 'relative', overflow: 'hidden' }}>
        <title>{part ? `${part.label} - ${part.series.title}` : 'Manga'}</title>
        {content}
        <ReaderHeader
            part={part}
            hidden={Boolean(part) && !barsShown}
            settings={part && <ReaderSettings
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
            />}
        />
        {part && <ReaderFooter
            shown={shown}
            count={count}
            rtl={mode === RIGHT_TO_LEFT}
            vertical={vertical}
            hidden={!barsShown}
            act={action => view.current.act(action)}
            goTo={number => (vertical ? view.current.goTo(number) : setPage(number))}
        />}
    </Layout>;
}
