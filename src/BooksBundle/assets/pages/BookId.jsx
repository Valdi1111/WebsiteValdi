import BookHeader from "@BooksBundle/components/books/BookHeader";
import BookFooter from "@BooksBundle/components/books/BookFooter";
import BookBody from "@BooksBundle/components/books/BookBody";
import BookContext from "@BooksBundle/components/books/BookContext";
import useMediaQuery from "@BooksBundle/components/books/useMediaQuery";
import BookOpenError, { openErrorKind } from "@BooksBundle/components/books/BookOpenError";
import SelectionFloatingMenu from "@BooksBundle/components/books/SelectionFloatingMenu";
import BookmarkModal from "@BooksBundle/components/books/modals/BookmarkModal.jsx";
import NoteModal from "@BooksBundle/components/books/modals/NoteModal.jsx";
import ImageViewModal from "@BooksBundle/components/books/modals/ImageViewModal.jsx";
import { useThemes } from "@CoreBundle/components/theme/ThemeContext";
import { useBookSettings } from "@BooksBundle/components/books/BookSettingsContext";
import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { useParams, useSearchParams } from "react-router";
import React from "react";
// import "@BooksBundle/styles/iframe.css";
import {
    FORCE_TEXT_COLOR, FONT, FONT_SIZE,
    SPACING, GAP, WIDTH,
    FORCE_FONT, FORCE_FONT_SIZE, JUSTIFY, BIONIC_READING, BIONIC_STRENGTH, BIONIC_STRENGTHS,
    LAYOUT,
    UPDATE_LAST_READ
} from "@BooksBundle/components/books/BookConstants";
import {theme as antdTheme, App} from "antd";

// Import Foliate-js custom element definition and Overlayer utilities
import { makeBook } from "@foliate/view.js";
import { Overlayer } from "@foliate/overlayer.js";
import { compare as compareCfi } from "@foliate/epubcfi.js";
import { makeHttpRangeReader } from "@BooksBundle/utils/httpRangeReader.js";
import { ignoreWrappersInCfis, wrapShownWordStarts, wrapWordStarts } from "@BooksBundle/utils/bionicReading.js";
import {
    drawBookmarkMarker, collapseRangeToFirstChar, getParagraphStartRange, joinLineRects
} from "@BooksBundle/utils/bookOverlayer.js";
import { buildBookThemeCss, injectStylesheetToDoc } from "@BooksBundle/utils/bookThemeCss.js";
import { checkAnnotations, locateNote, locatePosition, quotePoint, quoteRange, rangeMatches } from "@BooksBundle/utils/textAnchor.js";
import { chapterFiles, timeLeft as timeLeftAt } from "@BooksBundle/utils/bookChapters.js";
import { goToFraction, goToPage } from "@BooksBundle/utils/bookPages.js";
import { BookRenderers } from "@BooksBundle/utils/bookRenderers.js";
import {
    applyLayout, computeLayout, freeVerticalLines, hasFile, isAtEdge, scrollContainer
} from "@BooksBundle/utils/bookLayout.js";
import { fitPictures, markPictures } from "@BooksBundle/utils/bookPictures.js";
import { keyAction, listenToTouches, WheelGestures } from "@BooksBundle/utils/pageTurns.js";

/** From here on a fraction of the book is 1: foliate adds up floats, and the last page can end a little before or after */
const END_OF_BOOK = 0.999999;

/** Page turns after which "Back to page N" goes away by itself */
const PAGE_TURNS_WITH_BACK = 3;

/** Page turns that can wait for the one in progress: more would go on after the keys are released */
const MOST_WAITING_TURNS = 5;

/** The part of the window, on each side, where a tap turns the page */
const TAP_EDGE = 0.25;

/** Pixels a finger must move past the end of a file, in the continuous scroll, to go on to the next one */
const TOUCH_PUSH = 120;

/** Phones and tablets, where the bars of the browser already take a part of the screen */
const TOUCH_SCREEN = '(pointer: coarse)';

const REDUCED_MOTION = '(prefers-reduced-motion: reduce)';

/** Whether the pages slide: for the turns of the reader, and for the end of a swipe, which foliate does by itself */
const animate = (renderer, animated) => renderer.toggleAttribute('animated', animated && !window.matchMedia(REDUCED_MOTION).matches);

/** foliate's draw functions, with the boxes of the same line joined (see joinLineRects()) */
const drawHighlight = (rects, options) => Overlayer.highlight(joinLineRects(rects), options);
const drawMatch = (rects, options) => Overlayer.outline(joinLineRects(rects), options);

/** How foliate names the annotation of a search match, before its CFI */
const SEARCH_PREFIX = 'foliate-search:';

export default function BookId() {
    const { token: { colorBgElevated, colorText, colorLink, colorLinkHover, colorPrimary } } = antdTheme.useToken();
    const [contentsDrawerOpen, setContentsDrawerOpen] = React.useState(false);
    const [settingsDrawerOpen, setSettingsDrawerOpen] = React.useState(false);
    const { message } = App.useApp();
    const { settings, setSetting } = useBookSettings();
    const [theme, setTheme] = useThemes();

    // Book, rendition and container DOM refs
    const book = React.useRef(null);
    const renditionRef = React.useRef(null);
    // Puts the paginator or the continuous scroll in the view (utils/bookRenderers.js)
    const renderersRef = React.useRef(null);
    const viewerRef = React.useRef(null);
    const isRendering = React.useRef(false);

    // How the pages are laid out now (PageLayout of bookLayout.js; {fixed: true} for a book with fixed pages), null
    // until a book is open
    const [pageLayout, setPageLayout] = React.useState(null);

    // On a touch screen the header and the footer are over the text, hidden until a tap in the middle of it
    const barsOver = useMediaQuery(TOUCH_SCREEN);
    const [barsShown, setBarsShown] = React.useState(false);
    React.useEffect(() => setBarsShown(false), [barsOver]);
    const barsOverRef = React.useRef(false);
    barsOverRef.current = barsOver;
    const barsHiddenRef = React.useRef(false);
    barsHiddenRef.current = barsOver && !barsShown;

    // State for loading screen
    const [loading, setLoading] = React.useState(true);

    // Why the book could not be opened: {kind, detail, path} (BookOpenError), null when it could
    const [openError, setOpenError] = React.useState(null);
    // Bumped by "Try again"
    const [attempt, setAttempt] = React.useState(0);

    // Unified book location (position, current/total pages and progress fraction). displayedBook is the id of the book
    // when foliate reported the location, so that a page of it was displayed; without it, it is the saved one
    const [location, setLocation] = React.useState({
        position: null,
        current: 0,
        total: 100,
        fraction: 0
    });
    const locationRef = React.useRef(location);
    locationRef.current = location;

    // Book data
    const [title, setTitle] = React.useState('');
    const [navigation, setNavigation] = React.useState([]);
    // Right-to-left book: its next page is on the left
    const [rtl, setRtl] = React.useState(false);
    const [chapter, setChapter] = React.useState(null);
    const [section, setSection] = React.useState(null);
    // Minutes left in the chapter and in the book (utils/bookChapters.js)
    const [timeLeft, setTimeLeft] = React.useState(null);
    const chapterRef = React.useRef(null);
    chapterRef.current = chapter;

    // Bookmarks and Notes state
    const [bookmarks, setBookmarks] = React.useState([]);
    const bookmarksRef = React.useRef([]);
    bookmarksRef.current = bookmarks;

    const [notes, setNotes] = React.useState([]);
    const notesRef = React.useRef([]);
    notesRef.current = notes;

    // Notes listed in reading order; a CFI that does not parse goes last
    const notesInReadingOrder = React.useMemo(() => [...notes].sort((a, b) => {
        try {
            return compareCfi(a.cfi, b.cfi);
        } catch (e) {
            return 0;
        }
    }), [notes]);

    // Mode to allow user to click any paragraph in the book to place an exact bookmark
    const [bookmarkPickMode, setBookmarkPickMode] = React.useState(false);
    const bookmarkPickModeRef = React.useRef(false);
    bookmarkPickModeRef.current = bookmarkPickMode;
    // The bars would cover some paragraphs, and a tap does not hide them in this mode
    React.useEffect(() => setBarsShown(false), [bookmarkPickMode]);

    // Floating selection menu state
    const [selectionMenu, setSelectionMenu] = React.useState({
        open: false,
        x: 0,
        y: 0,
        placement: 'top',
        cfi: '',
        text: '',
        chapter: ''
    });

    // Document, range and section of the current selection: its anchor is computed when it is saved
    const selectionSourceRef = React.useRef(null);

    // Bookmarks and notes are drawn only once checked against the book (see repairAnnotations)
    const annotationsReadyRef = React.useRef(false);

    // The search matches outlined in the book: {cfi, index}. index (their file) only for the search in a chapter:
    // foliate keeps the matches of its last search, and that one makes a search for each file
    const matchesRef = React.useRef([]);

    // Note creation / editing modal state
    const [noteModal, setNoteModal] = React.useState({
        open: false,
        id: null,
        cfi: '',
        text: '',
        note: '',
        color: '#ffeb3b',
        chapter: '',
        anchor: null
    });

    // Bookmark editing modal state
    const [bookmarkModal, setBookmarkModal] = React.useState({ open: false, id: null, label: '' });

    // Image modal
    const [imageModal, setImageModal] = React.useState({ open: false, src: '', alt: '' });

    // Track pending unsaved progress
    const pendingLocationRef = React.useRef(null);
    const settingsRef = React.useRef(settings);
    settingsRef.current = settings;

    const api = useBackendApi();
    const apiRef = React.useRef(api);
    apiRef.current = api;

    const { bookId } = useParams();
    // ?note=: the note to open the book at, in place of the saved position
    const [searchParams, setSearchParams] = useSearchParams();
    const wantedNoteRef = React.useRef(null);
    wantedNoteRef.current = searchParams.get('note');
    // The book still shows that note, in any layout: the saved position is not replaced until the reader moves
    const atNoteRef = React.useRef(false);

    // Track currently active section documents rendered by Foliate
    const activeDocsRef = React.useRef(new Set());

    /**
     * Clear active browser text selections across all loaded chapter documents
     */
    const clearActiveSelections = React.useCallback(() => {
        activeDocsRef.current.forEach(doc => {
            try {
                doc.getSelection()?.removeAllRanges();
            } catch (e) {
                // Ignore unloaded docs
            }
        });
        setSelectionMenu(prev => prev.open ? { ...prev, open: false } : prev);
    }, []);

    /**
     * Draw or remove a note annotation on Foliate view
     */
    const renderNoteAnnotation = React.useCallback((noteItem, remove = false) => {
        const view = renditionRef.current;
        if (!view || !view.addAnnotation || !noteItem?.cfi) return;
        view.addAnnotation({
            value: noteItem.cfi,
            type: 'note',
            color: noteItem.color || '#ffeb3b',
            note: noteItem.note,
            id: noteItem.id
        }, remove);
    }, []);

    /**
     * Draw or remove a Word-style bookmark indicator on Foliate view
     */
    const renderBookmarkAnnotation = React.useCallback((bookmarkItem, remove = false) => {
        const view = renditionRef.current;
        if (!view || !view.addAnnotation || !bookmarkItem?.cfi) return;
        view.addAnnotation({
            value: bookmarkItem.cfi,
            type: 'bookmark',
            color: '#ff4d4f',
            label: bookmarkItem.label,
            id: bookmarkItem.id
        }, remove);
    }, []);

    /**
     * Anchor of a point (see utils/textAnchor.js): the text from the start of `source.range`, and its section.
     * Without a source, the first visible character of the page. Never stops the save it belongs to.
     * @param {?{doc: Document, range: Range, index: number}} source
     * @returns {{text?: string, prefix?: string, section_href?: string}}
     */
    const pointAnchor = React.useCallback((source = null) => {
        const view = renditionRef.current;
        try {
            let point = source;
            if (!point) {
                const location = view?.lastLocation;
                const doc = location?.range?.startContainer?.ownerDocument;
                if (!doc) return {};
                point = { doc, range: collapseRangeToFirstChar(doc, location.range), index: location.section?.current };
            }
            const quote = quotePoint(point.doc, point.range);
            return { text: quote.text, prefix: quote.prefix, section_href: view?.book?.sections[point.index]?.id ?? null };
        } catch (e) {
            console.error("Could not anchor the point:", e);
            return {};
        }
    }, []);

    /**
     * Anchor of the current selection as a highlight: the text around it, and its section. The note keeps the
     * selected text as its own text, unless that text is not the one of the range (the selection renders some
     * content differently from the DOM, e.g. ruby annotations or hidden text): then the range's text, which is the
     * one the next check compares with.
     * @param {string} selectedText
     * @returns {{text?: string, prefix?: string, suffix?: string, section_href?: string}}
     */
    const selectionAnchor = React.useCallback((selectedText) => {
        const source = selectionSourceRef.current;
        const view = renditionRef.current;
        if (!source) return {};
        try {
            const quote = quoteRange(source.doc, source.range);
            const anchor = { prefix: quote.prefix, suffix: quote.suffix, section_href: view?.book?.sections[source.index]?.id ?? null };
            if (!rangeMatches(source.doc, source.range, { text: selectedText }, 'note')) {
                anchor.text = quote.text;
            }
            return anchor;
        } catch (e) {
            console.error("Could not anchor the selection:", e);
            return {};
        }
    }, []);

    /**
     * Add a bookmark at a specific CFI or fallback to current reading location
     * @param {?string} customLabel
     * @param {?string} customCfi
     * @param {?{doc: Document, range: Range, index: number}} source the point to anchor (default: the page)
     */
    const addBookmark = React.useCallback((customLabel = null, customCfi = null, source = null) => {
        const targetCfi = customCfi || locationRef.current?.position;
        if (!targetCfi) return;

        const payload = {
            cfi: targetCfi,
            label: customLabel || chapterRef.current?.label || `Page ${locationRef.current?.current || 1}`,
            chapter: chapterRef.current?.label || null,
            fraction: locationRef.current?.fraction || 0,
            ...pointAnchor(source)
        };

        apiRef.current
            .withErrorHandling()
            .books()
            .addBookmark(bookId, payload)
            .then(res => {
                console.debug("Bookmark created:", res.data);
                setBookmarks(prevList => [res.data, ...prevList]);
                renderBookmarkAnnotation(res.data, false);
                message.success("Bookmark saved");
            });
    }, [bookId, message, renderBookmarkAnnotation, pointAnchor]);

    const addBookmarkRef = React.useRef(addBookmark);
    addBookmarkRef.current = addBookmark;

    /**
     * Delete an existing bookmark
     */
    const deleteBookmark = React.useCallback((bookmarkId) => {
        const target = bookmarksRef.current.find(b => b.id === bookmarkId);
        apiRef.current
            .withErrorHandling()
            .books()
            .deleteBookmark(bookId, bookmarkId)
            .then(() => {
                console.debug("Bookmark deleted:", bookmarkId);
                if (target) {
                    renderBookmarkAnnotation(target, true);
                }
                setBookmarks(prevList => prevList.filter(item => item.id !== bookmarkId));
                setBookmarkModal(prev => ({ ...prev, open: false }));
                message.success("Bookmark deleted");
            });
    }, [bookId, message, renderBookmarkAnnotation]);

    const openBookmarkModal = React.useCallback(({ id, label }) => {
        setBookmarkModal({ open: true, id, label: label ?? '' });
    }, []);

    /**
     * Save the label of a bookmark from the modal
     */
    const saveBookmarkModal = React.useCallback(() => {
        apiRef.current
            .withErrorHandling()
            .books()
            .editBookmark(bookId, bookmarkModal.id, { label: bookmarkModal.label.trim() })
            .then(res => {
                console.debug("Bookmark updated:", res.data);
                setBookmarks(prevList => prevList.map(b => b.id === res.data.id ? { ...b, label: res.data.label } : b));
                setBookmarkModal(prev => ({ ...prev, open: false }));
                message.success("Bookmark updated");
            });
    }, [bookId, bookmarkModal, message]);

    /**
     * Create a 1-tap quick highlight directly from the floating selection toolbar
     */
    const quickHighlight = React.useCallback((color) => {
        if (!selectionMenu.cfi) return;

        apiRef.current
            .withErrorHandling()
            .books()
            .addNote(bookId, {
                cfi: selectionMenu.cfi,
                text: selectionMenu.text,
                note: '',
                color: color,
                chapter: selectionMenu.chapter,
                ...selectionAnchor(selectionMenu.text)
            })
            .then(res => {
                console.debug("Quick highlight created:", res.data);
                setNotes(prevList => [res.data, ...prevList]);
                renderNoteAnnotation(res.data, false);
                clearActiveSelections();
                message.success("Highlight saved");
            });
    }, [bookId, selectionMenu, renderNoteAnnotation, clearActiveSelections, message, selectionAnchor]);

    /**
     * Open the full note modal from the current text selection
     */
    const openNoteModalFromSelection = React.useCallback(() => {
        setNoteModal({
            open: true,
            id: null,
            cfi: selectionMenu.cfi,
            text: selectionMenu.text,
            note: '',
            color: '#ffeb3b',
            chapter: selectionMenu.chapter,
            anchor: selectionAnchor(selectionMenu.text)
        });
        clearActiveSelections();
    }, [selectionMenu, clearActiveSelections, selectionAnchor]);

    /**
     * Save (create or update) a note from the modal
     */
    const saveNoteModal = React.useCallback(() => {
        if (noteModal.id) {
            apiRef.current
                .withErrorHandling()
                .books()
                .editNote(bookId, noteModal.id, {
                    note: noteModal.note,
                    color: noteModal.color
                })
                .then(res => {
                    console.debug("Note updated:", res.data);
                    // A note whose text is no longer in the book stays marked, and is not drawn
                    const wasLost = notesRef.current.find(n => n.id === res.data.id)?.lost;
                    const updated = wasLost ? { ...res.data, lost: true } : res.data;
                    setNotes(prevList => prevList.map(n => n.id === updated.id ? updated : n));
                    if (!updated.lost) {
                        renderNoteAnnotation(updated, false);
                    }
                    setNoteModal(prev => ({ ...prev, open: false }));
                    message.success("Note updated");
                });
        } else {
            apiRef.current
                .withErrorHandling()
                .books()
                .addNote(bookId, {
                    cfi: noteModal.cfi,
                    text: noteModal.text,
                    note: noteModal.note,
                    color: noteModal.color,
                    chapter: noteModal.chapter,
                    ...(noteModal.anchor ?? {})
                })
                .then(res => {
                    console.debug("Note created:", res.data);
                    setNotes(prevList => [res.data, ...prevList]);
                    renderNoteAnnotation(res.data, false);
                    setNoteModal(prev => ({ ...prev, open: false }));
                    message.success("Note saved");
                });
        }
    }, [bookId, noteModal, renderNoteAnnotation, message]);

    /**
     * Delete an existing note
     */
    const deleteNote = React.useCallback((noteItem) => {
        const target = typeof noteItem === 'object' ? noteItem : notesRef.current.find(n => n.id === noteItem);
        if (!target) return;

        apiRef.current
            .withErrorHandling()
            .books()
            .deleteNote(bookId, target.id)
            .then(() => {
                console.debug("Note deleted:", target.id);
                renderNoteAnnotation(target, true);
                setNotes(prevList => prevList.filter(n => n.id !== target.id));
                setNoteModal(prev => ({ ...prev, open: false }));
                message.success("Note deleted");
            });
    }, [bookId, renderNoteAnnotation, message]);

    // Where the reader was before a jump (the slider, a page, the contents, a link...): {position, page}, for "Back to
    // page N"
    const [jumpOrigin, setJumpOrigin] = React.useState(null);
    const turnsSinceJumpRef = React.useRef(0);

    // While the slider is being dragged the book ignores the pointer: over its iframe, the page would not get the
    // mouse events that move and end the drag
    const [sliding, setSliding] = React.useState(false);

    /**
     * Runs a jump, then offers the way back to where the reader was, since the new position is saved by itself. After
     * several jumps in a row it is still the page the first one left.
     * @param {(view: object) => Promise<void>} go
     */
    // The place being read (a CFI), while only the layout changes around it; null once the reader moves. What the page
    // shown starts with is not enough: another layout has it in the middle of a page, and going back to the start of
    // that one each time would slip backwards
    const placeRef = React.useRef(null);
    // The return to it in progress, {renderer}, which is not a movement of the reader
    const returningRef = React.useRef(null);
    // The jump in progress, {ended: Promise}, which wins over the place held
    const navigationRef = React.useRef(null);
    // goTo() of foliate's view: view.goTo() goes through navigate()
    const viewGoToRef = React.useRef(null);

    /**
     * Makes a jump. Another renderer can take the place of the one it runs on (the reading mode changes, or the book
     * turns out to have vertical lines): then it is made again from the start on the new one.
     *
     * @param {(view: object) => Promise<*>} go reads view.renderer by itself
     */
    const navigate = React.useCallback(go => {
        const navigation = {};
        navigationRef.current = navigation;
        returningRef.current = null;
        placeRef.current = null;
        const isCurrent = () => navigationRef.current === navigation && Boolean(renditionRef.current);
        const run = async () => {
            try {
                let result;
                let renderer = null;
                while (isCurrent() && renditionRef.current.renderer !== renderer) {
                    ({ renderer } = renditionRef.current);
                    result = await go(renditionRef.current);
                }
                return result;
            } finally {
                if (navigationRef.current === navigation) {
                    navigationRef.current = null;
                }
            }
        };
        navigation.ended = run();
        return navigation.ended;
    }, []);

    /**
     * The place to go back to after a change of layout; null when there is none, or a jump is going elsewhere
     */
    const holdPlace = React.useCallback(() => {
        if (navigationRef.current) {
            return null;
        }
        placeRef.current ??= renditionRef.current?.lastLocation?.cfi ?? null;
        return placeRef.current;
    }, []);

    const returnTo = React.useCallback(async place => {
        const returning = { renderer: renditionRef.current?.renderer };
        returningRef.current = returning;
        try {
            await viewGoToRef.current?.(place);
        } finally {
            if (returningRef.current === returning) {
                returningRef.current = null;
            }
        }
    }, []);

    const jump = React.useCallback(async (go) => {
        const view = renditionRef.current;
        const { position, current } = locationRef.current;
        if (!view) {
            return;
        }
        clearActiveSelections();
        try {
            await navigate(go);
        } catch (e) {
            console.error("Could not jump:", e);
        }
        const reached = view.lastLocation?.cfi;
        turnsSinceJumpRef.current = 0;
        setJumpOrigin(origin => {
            const from = origin ?? (position ? { position, page: current + 1 } : null);
            return !from || !reached || reached === from.position ? null : from;
        });
    }, [clearActiveSelections, navigate]);

    /**
     * Goes to a place of the book: an entry of the contents, a CFI, a link
     * @param {string} target
     */
    const navigateTo = React.useCallback(target => jump(() => viewGoToRef.current?.(target)), [jump]);
    const navigateToRef = React.useRef(navigateTo);
    navigateToRef.current = navigateTo;

    const seekToFraction = React.useCallback(fraction => jump(view => goToFraction(view, fraction)), [jump]);
    const seekToPage = React.useCallback(page => jump(view => goToPage(view, page)), [jump]);

    const jumpBack = React.useCallback(() => {
        if (jumpOrigin) {
            clearActiveSelections();
            renditionRef.current?.goTo(jumpOrigin.position);
        }
        setJumpOrigin(null);
    }, [jumpOrigin, clearActiveSelections]);
    const dismissJumpBack = React.useCallback(() => setJumpOrigin(null), []);

    // A turn lasts as long as its animation, and foliate ignores what it is asked meanwhile: the next ones wait here
    const turnsRef = React.useRef({ running: false, waiting: 0 });

    /**
     * One page turn: a screen in the pages, almost a screen in the continuous scroll
     */
    const turnOnce = React.useCallback(async (direction, animated) => {
        const view = renditionRef.current;
        const renderer = view?.renderer;
        if (!renderer) {
            return;
        }
        let distance;
        if (renderer.scrolled) {
            // foliate's own scroll fails past the first and the last file, and then never moves again
            if (!renderer.continuous && isAtEdge(view, direction) && !hasFile(view, direction)) {
                return;
            }
            // Two lines are seen again: the last one may have been cut by the end of the screen
            distance = renderer.size - 2 * settingsRef.current[FONT_SIZE] * settingsRef.current[SPACING];
        }
        animate(renderer, animated);
        try {
            await (direction > 0 ? renderer.next(distance) : renderer.prev(distance));
        } finally {
            animate(renderer, true);
        }
    }, []);

    /**
     * Turns the page: 1 for the next one, -1 for the previous one
     */
    const turnPage = React.useCallback(async (direction) => {
        if (!renditionRef.current?.lastLocation) {
            return;
        }
        clearActiveSelections();
        const turns = turnsRef.current;
        if (turns.running) {
            turns.waiting = Math.max(-MOST_WAITING_TURNS, Math.min(turns.waiting + direction, MOST_WAITING_TURNS));
            return;
        }
        turns.running = true;
        try {
            const { renderer } = renditionRef.current ?? {};
            await turnOnce(direction, true);
            // The ones asked in another reading mode are not for this one
            while (turns.waiting !== 0 && renditionRef.current?.renderer === renderer) {
                const next = Math.sign(turns.waiting);
                turns.waiting -= next;
                await turnOnce(next, false);
            }
        } catch (e) {
            console.error("Could not turn the page:", e);
        } finally {
            turnsRef.current = { running: false, waiting: 0 };
        }
    }, [clearActiveSelections, turnOnce]);

    // The page on the left or on the right: in a right-to-left book the next page is the one on the left
    const turnLeft = React.useCallback(() => turnPage(book.current?.dir === 'rtl' ? 1 : -1), [turnPage]);
    const turnRight = React.useCallback(() => turnPage(book.current?.dir === 'rtl' ? -1 : 1), [turnPage]);

    /**
     * Goes to the start or to the end of the file at the top of the window; of the book, when each file is a page
     */
    const goToEdge = React.useCallback(end => {
        const view = renditionRef.current;
        if (!view?.lastLocation) {
            return;
        }
        // Decided now: the jump is made again when the reading mode changes meanwhile, on a renderer still without files
        const index = view.isFixedLayout
            ? (end ? view.book.sections.length - 1 : 0)
            : view.renderer.getContents()[0]?.index ?? view.lastLocation.section.current;
        jump(() => view.renderer.goTo({ index, anchor: () => (end ? 1 : 0) }));
    }, [jump]);

    const selectionMenuOpenRef = React.useRef(false);
    selectionMenuOpenRef.current = selectionMenu.open;

    // Something is open over the book, which then does not listen to the keys and the taps
    const coveredRef = React.useRef(false);
    coveredRef.current = contentsDrawerOpen || settingsDrawerOpen || noteModal.open || bookmarkModal.open || imageModal.open;

    /**
     * The keys of the reader, from the page and from the sections of the book
     * @param e event
     */
    const onKeyDown = React.useCallback((e) => {
        if (e.key === 'Escape') {
            const activeTag = document.activeElement?.tagName?.toLowerCase();
            if (activeTag !== 'input' && activeTag !== 'textarea') {
                if (bookmarkPickModeRef.current) {
                    setBookmarkPickMode(false);
                }
                clearActiveSelections();
            }
            return;
        }

        const view = renditionRef.current;
        const action = keyAction(e);
        // Until the book has shown something there is no page to turn, and the place it is opening at is not to be left
        if (!action || !view?.lastLocation || coveredRef.current) {
            return;
        }
        e.preventDefault();
        const turn = go => {
            // A key held down goes on at the pace of the pages, and stops when it is released
            if (!e.repeat || !turnsRef.current.running) {
                go();
            }
        };
        if (view.renderer.scrolled && (action === 'up' || action === 'down')) {
            const lines = 2 * settingsRef.current[FONT_SIZE] * settingsRef.current[SPACING];
            scrollContainer(view)?.scrollBy(0, action === 'down' ? lines : -lines);
        } else if (action === 'start' || action === 'end') {
            goToEdge(action === 'end');
        } else if (action === 'left' || action === 'right') {
            turn(action === 'left' ? turnLeft : turnRight);
        } else {
            turn(() => turnPage(action === 'down' || action === 'next' ? 1 : -1));
        }
    }, [turnPage, turnLeft, turnRight, goToEdge, clearActiveSelections]);

    // Attach global keyboard listener with cleanup
    React.useEffect(() => {
        window.addEventListener('keydown', onKeyDown);
        return () => {
            window.removeEventListener('keydown', onKeyDown);
        };
    }, [onKeyDown]);

    const updatePage = React.useCallback((detail, displayedBook) => {
        if (!detail || !book.current) {
            return;
        }
        const cfi = detail.cfi;
        const fraction = detail.fraction >= END_OF_BOOK ? 1 : detail.fraction ?? 0;
        const loc = detail.location;

        // update current chapter
        if (detail.tocItem) {
            setChapter({ id: detail.tocItem.id, label: detail.tocItem.label, href: detail.tocItem.href, cfi: detail.cfi });
        } else {
            setChapter(null);
        }
        setTimeLeft(timeLeftAt(renditionRef.current, detail));

        // update section
        const totalSections = book.current.sections ? book.current.sections.length : 1;
        setSection({
            current: detail.section ?? 0,
            total: totalSections
        });

        // update location (unifies current, total, position and fraction), with the anchor of its first character
        setLocation({
            position: cfi,
            current: loc?.current ?? 0,
            total: loc?.total ?? 100,
            fraction: fraction,
            anchor: pointAnchorRef.current(null),
            displayedBook
        });
    }, []);

    const pointAnchorRef = React.useRef(pointAnchor);
    pointAnchorRef.current = pointAnchor;

    // Keep latest updatePage in a ref to avoid recreating event listeners
    const updatePageRef = React.useRef(updatePage);
    updatePageRef.current = updatePage;

    /**
     * Build raw CSS string for book theme to ensure clean overrides
     */
    const getComputedCssString = React.useCallback(() => {
        return buildBookThemeCss(settings, {
            colorBgElevated,
            colorText,
            colorLink,
            colorLinkHover,
            colorPrimary
        });
    }, [colorBgElevated, colorText, colorLink, colorLinkHover, colorPrimary, settings]);

    // Keep CSS string updated in a ref so newly loaded section hooks always use the latest
    const cssStringRef = React.useRef('');
    cssStringRef.current = getComputedCssString();

    // Toggle CSS class on active iframe documents when bookmarkPickMode changes
    React.useEffect(() => {
        activeDocsRef.current.forEach(doc => {
            if (doc?.body) {
                doc.body.classList.toggle('bookmark-pick-mode', bookmarkPickMode);
            }
        });
    }, [bookmarkPickMode]);

    /**
     * Apply styles live without rebuilding the rendition
     */
    const updateThemeStyles = React.useCallback(() => {
        const view = renditionRef.current;
        if (!view) {
            return;
        }

        const cssString = getComputedCssString();

        // Update container background directly
        if (viewerRef.current) {
            viewerRef.current.style.backgroundColor = colorBgElevated;
        }

        // Apply styles to Foliate view renderer
        if (view.renderer?.setStyles) {
            view.renderer.setStyles(cssString);
        }

        // Live-update all actively mounted section documents in memory
        activeDocsRef.current.forEach(doc => {
            try {
                if (doc && doc.defaultView) {
                    injectStylesheetToDoc(doc, cssString, colorBgElevated, bookmarkPickModeRef.current);
                } else {
                    activeDocsRef.current.delete(doc);
                }
            } catch (e) {
                activeDocsRef.current.delete(doc);
            }
        });
    }, [getComputedCssString, colorBgElevated]);

    /**
     * Lays the pages out for the settings and the size of the reading area
     */
    const applyLayoutSettings = React.useCallback(() => {
        const view = renditionRef.current;
        const { clientWidth: width = 0, clientHeight: height = 0 } = viewerRef.current ?? {};
        if (!view?.renderer || width === 0 || height === 0) {
            return;
        }
        view.style.width = '100%';
        view.style.height = '100%';

        let layout;
        if (view.isFixedLayout) {
            layout = { fixed: true, scrolled: false, columns: width > height ? 2 : 1, textWidth: width };
            pageLayoutRef.current = layout;
        } else {
            layout = computeLayout(settingsRef.current, { width, height });
            layout.fileByFile = layout.scrolled && !renderersRef.current.canScrollOn;
            // The sections that load from here on are for this layout
            pageLayoutRef.current = layout;
            const place = holdPlace();
            const another = renderersRef.current.use(layout.scrolled);
            view.renderer.getContents().forEach(({ doc }) => fitPictures(doc, layout));
            applyLayout(view.renderer, layout, { width, height });
            if (another) {
                animate(view.renderer, true);
                if (place) {
                    returnTo(place);
                }
            }
        }
        setPageLayout(current => (JSON.stringify(current) === JSON.stringify(layout) ? current : layout));
    }, [holdPlace, returnTo]);

    // The same, for the sections that load later
    const pageLayoutRef = React.useRef(null);

    const applyLayoutSettingsRef = React.useRef(applyLayoutSettings);
    applyLayoutSettingsRef.current = applyLayoutSettings;

    /**
     * Load book, bookmarks and notes
     */
    React.useEffect(() => {
        setLoading(true);
        setOpenError(null);
        setJumpOrigin(null);
        placeRef.current = null;
        atNoteRef.current = false;
        let active = true;
        annotationsReadyRef.current = false;
        // What could not be saved for another book is not a position of this one
        pendingLocationRef.current = null;

        const disposeView = () => {
            const view = renditionRef.current;
            renditionRef.current = null;
            book.current = null;
            activeDocsRef.current.clear();
            try {
                view?.close?.();
            } catch (e) {
                // foliate's renderer cannot be closed before it has displayed a section
                console.debug("The book was closed before a page of it was displayed");
            }
            view?.remove?.();
            renderersRef.current?.closed();
            renderersRef.current = null;
        };

        const atEdge = direction => {
            const view = renditionRef.current;
            const { scrolled, continuous } = view?.renderer ?? {};
            return Boolean(scrolled && !continuous) && isAtEdge(view, direction) && hasFile(view, direction);
        };

        const wheel = new WheelGestures(direction => turnPage(direction), atEdge);
        const onWheel = event => {
            const { renderer } = renditionRef.current ?? {};
            if (renderer && !renderer.continuous) {
                wheel.handle(event, Boolean(renderer.scrolled));
            }
        };

        // The fingers. In the pages foliate follows them by itself and turns one page for each swipe; here is what it
        // leaves out: the books with fixed pages, the end of a file in its own scroll, and the taps
        let edges = {};
        let annotationShownAt = -Infinity;
        const startTouch = () => {
            edges = { 1: atEdge(1), [-1]: atEdge(-1) };
            // The tap that closes something is not for the page
            return selectionMenuOpenRef.current || document.querySelector('.ant-popover:not(.ant-popover-hidden)') !== null;
        };
        const endTouch = ({ dx, dy, still }) => {
            const view = renditionRef.current;
            const bound = viewerRef.current?.getBoundingClientRect();
            if (!view?.renderer || !bound || window.visualViewport?.scale > 1) {
                return;
            }
            if (still) {
                // At the end of every touch foliate slides to the nearest page, in the next frame: after a tap this
                // would last longer than the turn, also than the one of the tap before, and undo it
                const { renderer } = view;
                animate(renderer, false);
                requestAnimationFrame(() => animate(renderer, true));
                return;
            }
            if (view.isFixedLayout && Math.abs(dx) > bound.width * 0.1 && Math.abs(dy) < bound.height * 0.1) {
                (dx > 0 ? turnLeft : turnRight)();
            } else if (Math.abs(dy) >= TOUCH_PUSH && edges[-Math.sign(dy)]) {
                turnPage(-Math.sign(dy));
            }
        };
        const sideOf = x => x < TAP_EDGE ? -1 : x > 1 - TAP_EDGE ? 1 : 0;
        // The edges turn the pages, the middle shows and hides the bars over the book. Any other tap is the browser's. A
        // mouse, or the trackpad of a tablet, has only the middle
        const takesTap = (x, mouse) => {
            if (coveredRef.current || bookmarkPickModeRef.current
                // Zoomed in with two fingers, a little more than 1 to allow for one that goes back to it
                || window.visualViewport?.scale > 1.01) {
                return false;
            }
            return sideOf(x) === 0 ? barsOverRef.current : !mouse && !renditionRef.current?.renderer?.scrolled;
        };
        const onTap = x => {
            if (performance.now() - annotationShownAt < 300) {
                return;
            }
            const side = sideOf(x);
            if (side === 0) {
                setBarsShown(shown => !shown);
            } else {
                // After what foliate does at the end of a touch (see endTouch)
                requestAnimationFrame(() => (side < 0 ? turnLeft : turnRight)());
            }
        };
        let stopListening = () => {};

        // Without error toasts: an error shows in place of the book
        const books = apiRef.current.books();
        Promise.all([
            books.getId(bookId),
            books.getBookmarks(bookId),
            books.getNotes(bookId),
        ])
            .then(async ([res, bookmarksRes, notesRes]) => {
                if (!active) {
                    return;
                }
                console.debug("Loading book", bookId);
                setTitle(res.data.book_metadata.title);
                setBookmarks(bookmarksRes?.data || []);
                setNotes(notesRes?.data || []);

                // Initialize location from backend progress
                setLocation({
                    position: res.data.book_progress?.position ?? null,
                    current: res.data.book_progress?.current ?? 0,
                    total: res.data.book_progress?.total ?? 100,
                    fraction: res.data.book_progress?.fraction ?? 0
                });

                if (res.data.file_status !== 'available') {
                    setOpenError({ kind: res.data.file_status, path: res.data.url });
                    setLoading(false);
                    return;
                }

                const area = viewerRef.current;
                if (!area || isRendering.current) {
                    return;
                }
                isRendering.current = true;

                // Ensure container is clean
                area.innerHTML = '';

                // On the margins around the text; each section has its own listeners
                area.addEventListener('wheel', onWheel, { passive: false });
                const stopTouches = listenToTouches(area, { onStart: startTouch, onEnd: endTouch, takesTap, onTap });
                stopListening = () => {
                    area.removeEventListener('wheel', onWheel);
                    stopTouches();
                };

                const foliateView = document.createElement('foliate-view');
                // Ensure custom element is treated as block to correctly compute dimensions
                foliateView.style.display = 'block';
                foliateView.style.width = '100%';
                foliateView.style.height = '100%';
                area.appendChild(foliateView);

                renditionRef.current = foliateView;
                const renderers = new BookRenderers(foliateView);
                renderersRef.current = renderers;

                // Render all currently loaded notes and bookmarks onto Foliate Overlayer, once checked against the
                // book; those whose text is no longer in it are not drawn
                const applyAllAnnotationsToView = (index = null) => {
                    if (!annotationsReadyRef.current) {
                        return;
                    }
                    const isShown = item => item?.cfi && !item.lost
                        && (index === null || foliateView.resolveCFI(item.cfi).index === index);
                    notesRef.current.forEach(noteItem => {
                        if (isShown(noteItem)) {
                            foliateView.addAnnotation({
                                value: noteItem.cfi,
                                type: 'note',
                                color: noteItem.color || '#ffeb3b',
                                note: noteItem.note,
                                id: noteItem.id
                            });
                        }
                    });
                    bookmarksRef.current.forEach(bmItem => {
                        if (isShown(bmItem)) {
                            foliateView.addAnnotation({
                                value: bmItem.cfi,
                                type: 'bookmark',
                                color: '#ff4d4f',
                                label: bmItem.label,
                                id: bmItem.id
                            });
                        }
                    });
                };

                /**
                 * Checks every bookmark and note against the book (utils/textAnchor.js): those whose text moved get
                 * their new CFI, those saved without an anchor get one, both saved back; those whose text is gone
                 * are marked "lost". Then draws them.
                 */
                const repairAnnotations = async () => {
                    const entries = [
                        ...notesRef.current.map(item => ({ kind: 'note', item })),
                        ...bookmarksRef.current.map(item => ({ kind: 'bookmark', item })),
                    ];
                    let results = [];
                    try {
                        results = await checkAnnotations(foliateView, entries);
                    } catch (e) {
                        console.error("Could not check the bookmarks and notes against the book:", e);
                    }
                    if (!active) {
                        return;
                    }
                    const changed = { note: new Map(), bookmark: new Map() };
                    for (const { kind, item, status, update } of results) {
                        if (status === 'lost') {
                            changed[kind].set(item.id, { ...item, lost: true });
                            continue;
                        }
                        if ((status === 'moved' || status === 'backfill') && update) {
                            const body = Object.fromEntries(Object.entries(update).filter(([, value]) => value !== null && value !== undefined));
                            changed[kind].set(item.id, { ...item, ...body });
                            const books = apiRef.current.books();
                            (kind === 'note' ? books.editNote(bookId, item.id, body) : books.editBookmark(bookId, item.id, body))
                                .catch(err => console.error(`Could not save the new anchor of ${kind} ${item.id}:`, err));
                        }
                    }
                    if (results.some(r => r.status === 'moved' || r.status === 'lost')) {
                        console.debug("Bookmarks and notes checked against the book:", results.map(r => `${r.kind} ${r.item.id}: ${r.status}`));
                    }
                    notesRef.current = notesRef.current.map(note => changed.note.get(note.id) ?? note);
                    bookmarksRef.current = bookmarksRef.current.map(bookmark => changed.bookmark.get(bookmark.id) ?? bookmark);
                    setNotes(notesRef.current);
                    setBookmarks(bookmarksRef.current);
                    annotationsReadyRef.current = true;
                    applyAllAnnotationsToView();
                };

                // Listen to relocate events using ref to decouple handler from dependency array
                foliateView.addEventListener('relocate', (e) => {
                    if (!active) {
                        return;
                    }
                    setSelectionMenu(prev => prev.open ? { ...prev, open: false } : prev);
                    updatePageRef.current?.(e.detail, bookId);
                });

                // Emitted by the view when a section gets its overlayer ("create-overlayer" is the renderer's own event)
                foliateView.addEventListener('create-overlay', ({ detail }) => {
                    queueMicrotask(() => {
                        applyAllAnnotationsToView(detail.index);
                        matchesRef.current.filter(({ index }) => index === detail.index)
                            .forEach(({ cfi }) => foliateView.addAnnotation({ value: SEARCH_PREFIX + cfi }));
                    });
                });

                // A link of the book to another place of it, which foliate would follow by itself
                foliateView.addEventListener('link', e => {
                    e.preventDefault();
                    navigateToRef.current(e.detail.href);
                });

                // Handle drawing highlights and bookmark icons on Foliate Overlayer
                foliateView.addEventListener('draw-annotation', (e) => {
                    const { draw, annotation, range, doc } = e.detail;
                    if (annotation.type === 'bookmark') {
                        // Collapse any range (full-page view, paragraph, or text selection) to its first visible char
                        if (range && doc) {
                            const startCharRange = collapseRangeToFirstChar(doc, range);
                            range.setStart(startCharRange.startContainer, startCharRange.startOffset);
                            range.setEnd(startCharRange.endContainer, startCharRange.endOffset);
                        }

                        draw(drawBookmarkMarker, {
                            color: annotation.color || '#ff4d4f',
                            onClick: () => {
                                const existingBookmark = bookmarksRef.current.find(
                                    b => b.id === annotation.id || b.cfi === annotation.value
                                );
                                if (existingBookmark) {
                                    openBookmarkModal(existingBookmark);
                                }
                            }
                        });
                    } else {
                        draw(drawHighlight, { color: annotation.color || '#ffeb3b' });
                    }
                });

                // Handle clicking an existing note highlight in the book (bookmarks are handled exclusively by their icon)
                foliateView.addEventListener('show-annotation', (e) => {
                    const { value } = e.detail;
                    annotationShownAt = performance.now();

                    const existingNote = notesRef.current.find(n => n.cfi === value);
                    if (existingNote) {
                        setNoteModal({
                            open: true,
                            id: existingNote.id,
                            cfi: existingNote.cfi,
                            text: existingNote.text || '',
                            note: existingNote.note || '',
                            color: existingNote.color || '#ffeb3b',
                            chapter: existingNote.chapter || ''
                        });
                    }
                });

                // Automatically inject current dynamic style whenever new chapter content loads
                foliateView.addEventListener('load', (e) => {
                    const doc = e.detail?.doc;
                    const index = e.detail?.index;
                    if (doc) {
                        // Register active document to enable instant live style updates
                        activeDocsRef.current.add(doc);

                        let mouseTimer = null;
                        let selectionTimer = null;
                        let isTouching = false;

                        // Attach keyboard navigation directly to iframe document so focus inside book doesn't block arrows
                        doc.addEventListener('keydown', onKeyDown);

                        // Clean up when document is unloaded
                        if (doc.defaultView) {
                            doc.defaultView.addEventListener('unload', () => {
                                if (mouseTimer) window.clearTimeout(mouseTimer);
                                if (selectionTimer) window.clearTimeout(selectionTimer);
                                doc.removeEventListener('keydown', onKeyDown);
                                activeDocsRef.current.delete(doc);
                            }, { once: true });
                        }

                        injectStylesheetToDoc(doc, cssStringRef.current, colorBgElevated, bookmarkPickModeRef.current);

                        // Before the first layout of the section
                        if (!foliateView.isFixedLayout && pageLayoutRef.current) {
                            freeVerticalLines(doc);
                            markPictures(doc);
                            fitPictures(doc, pageLayoutRef.current);
                        }
                        if (settingsRef.current[BIONIC_READING] && !foliateView.isFixedLayout) {
                            wrapWordStarts(doc, BIONIC_STRENGTHS[settingsRef.current[BIONIC_STRENGTH]].percent);
                        }

                        setTimeout(() => {
                            applyAllAnnotationsToView(index);
                        }, 50);

                        const updateSelectionMenu = () => {
                            const selection = doc.getSelection();
                            if ((!selection || selection.isCollapsed) && doc !== selectionSourceRef.current?.doc) {
                                // The menu open now is for the selection of another section
                                return;
                            }
                            if (!selection || selection.isCollapsed) {
                                setSelectionMenu(prev => prev.open ? { ...prev, open: false } : prev);
                                return;
                            }

                            const selectedText = selection.toString().trim();
                            if (!selectedText) {
                                setSelectionMenu(prev => prev.open ? { ...prev, open: false } : prev);
                                return;
                            }

                            const range = selection.getRangeAt(0);
                            const rect = range.getBoundingClientRect();
                            if (rect.width === 0 && rect.height === 0) return;

                            const frameElement = doc.defaultView?.frameElement;
                            const frameRect = frameElement
                                ? frameElement.getBoundingClientRect()
                                : { left: 0, top: 0 };

                            const absX = frameRect.left + rect.left + (rect.width / 2);
                            const isMobile = window.matchMedia('(pointer: coarse)').matches;
                            const placeBottom = isMobile || (frameRect.top + rect.top < 90);
                            const absY = placeBottom
                                ? frameRect.top + rect.bottom + 12
                                : frameRect.top + rect.top - 12;

                            const cfi = foliateView.getCFI(index, range);
                            selectionSourceRef.current = { doc, range: range.cloneRange(), index };

                            setSelectionMenu({
                                open: true,
                                x: Math.max(150, Math.min(window.innerWidth - 150, absX)),
                                y: Math.max(16, Math.min(window.innerHeight - 60, absY)),
                                placement: placeBottom ? 'bottom' : 'top',
                                cfi: cfi,
                                text: selectedText,
                                chapter: chapterRef.current?.label || null
                            });
                        };

                        doc.addEventListener('selectionchange', () => {
                            if (selectionTimer) window.clearTimeout(selectionTimer);
                            selectionTimer = window.setTimeout(() => {
                                if (!isTouching) {
                                    updateSelectionMenu();
                                }
                            }, 250);
                        });

                        doc.addEventListener('mouseup', () => {
                            setTimeout(updateSelectionMenu, 40);
                        });

                        // Open image view modal when clicking on img or svg image inside chapter iframe
                        // Handle paragraph bookmark pick mode
                        doc.addEventListener('click', evt => {
                            const target = evt.target;
                            const tag = target?.tagName ? target.tagName.toLowerCase() : '';

                            // Check if user is picking a specific paragraph for a bookmark (or holding Alt+Click)
                            if (bookmarkPickModeRef.current || evt.altKey) {
                                const blockNode = target?.closest?.('p, li, h1, h2, h3, h4, h5, h6, blockquote');
                                if (blockNode) {
                                    evt.preventDefault();
                                    evt.stopPropagation();

                                    // Always target the exact beginning of the paragraph's text
                                    const startCharRange = getParagraphStartRange(doc, blockNode);
                                    const cfi = foliateView.getCFI(index, startCharRange);

                                    const rawText = blockNode.textContent?.trim() || '';
                                    const snippet = rawText
                                        ? `«${rawText.slice(0, 65)}${rawText.length > 65 ? '…' : ''}»`
                                        : null;

                                    addBookmarkRef.current(snippet, cfi, { doc, range: startCharRange, index });
                                    setBookmarkPickMode(false);
                                    return;
                                }
                            }

                            // Pages that are pictures leave no other place for the tap that shows the header and the
                            // footer; the next one opens the picture
                            if (foliateView.isFixedLayout && barsHiddenRef.current) {
                                return;
                            }

                            if (tag === 'img') {
                                evt.preventDefault();
                                setImageModal({
                                    open: true,
                                    src: target.currentSrc || target.src,
                                    alt: target.alt || 'Image from book'
                                });
                            } else if (tag === 'image') {
                                evt.preventDefault();
                                const href = target.getAttribute('xlink:href') || target.getAttribute('href');
                                if (href) {
                                    // Resolve relative SVG image path against iframe document location
                                    const resolvedSrc = new URL(href, doc.location.href).href;
                                    setImageModal({
                                        open: true,
                                        src: resolvedSrc,
                                        alt: 'Image from book'
                                    });
                                }
                            }
                        });

                        // Not in the continuous scroll, where the browser would wait for it before scrolling
                        if (!foliateView.renderer.continuous) {
                            doc.addEventListener('wheel', onWheel, { passive: false });
                        }
                        listenToTouches(doc, {
                            onStart: () => {
                                isTouching = true;
                                return startTouch() || !(doc.getSelection()?.isCollapsed ?? true);
                            },
                            onEnd: touch => {
                                isTouching = false;
                                const selection = doc.getSelection();
                                if (selection && !selection.isCollapsed && selection.toString().trim().length > 0) {
                                    updateSelectionMenu();
                                } else {
                                    endTouch(touch);
                                }
                            },
                            takesTap,
                            onTap,
                        });

                        // Hide cursor after 3 seconds
                        let cursorVisible = true;
                        doc.documentElement.onmousemove = () => {
                            if (mouseTimer) {
                                window.clearTimeout(mouseTimer);
                            }
                            if (!cursorVisible) {
                                doc.documentElement.style.cursor = 'default';
                                cursorVisible = true;
                            }
                            mouseTimer = window.setTimeout(() => {
                                mouseTimer = null;
                                doc.documentElement.style.cursor = 'none';
                                cursorVisible = false;
                            }, 3000);
                        };
                    }
                });

                // Set container background
                area.style.backgroundColor = colorBgElevated;

                const downloadUrl = apiRef.current.books().epubUrl(res.data.id);

                // 1. Initialize HTTP range reader with 256 KB chunk cache
                const rangeReader = await makeHttpRangeReader(downloadUrl);

                // 2. Create book model
                const bookModel = await makeBook(rangeReader);

                if (!active) {
                    return;
                }

                // 3. Pass opened book model to foliate-view
                await foliateView.open(bookModel);
                if (!active) {
                    return;
                }
                renderers.opened();
                viewGoToRef.current = foliateView.goTo.bind(foliateView);
                foliateView.goTo = place => navigate(() => viewGoToRef.current(place));
                renderers.on('unload', ({ detail }) => activeDocsRef.current.delete(detail.doc));
                renderers.on('vertical', () => {
                    renderers.hasVerticalLines = true;
                    applyLayoutSettingsRef.current();
                });
                book.current = foliateView.book;
                ignoreWrappersInCfis(foliateView);
                setRtl(foliateView.book.dir === 'rtl');

                // Page turns, whatever made them (buttons, keys, wheel, foliate's own swipes, the continuous scroll),
                // for "Back to page N". A swipe or a tap can report the same page again
                let turnedTo = null;
                renderers.on('relocate', e => {
                    const cfi = foliateView.lastLocation?.cfi;
                    const { reason } = e.detail;
                    // No reason: a turn with the buttons or the keys in foliate's own scroll
                    const moved = [null, 'page', 'snap', 'scroll', 'scrolling'].includes(reason) && cfi !== turnedTo;
                    const returning = returningRef.current?.renderer === foliateView.renderer;
                    if (moved || (reason === 'navigation' && !returning)) {
                        placeRef.current = null;
                        atNoteRef.current = false;
                    }
                    if (reason === 'scrolling') {
                        // In the middle of a movement, which counts once it is over
                        setBarsShown(false);
                        return;
                    }
                    if (moved) {
                        setBarsShown(false);
                        turnsSinceJumpRef.current += 1;
                        if (turnsSinceJumpRef.current >= PAGE_TURNS_WITH_BACK) {
                            setJumpOrigin(null);
                        }
                    }
                    turnedTo = cfi;
                });

                // In its own scroll foliate takes the first movement after a jump for the jump itself, and does not tell
                // where it ends. A scroll event once it is over makes it look again
                let toldStart = 0;
                let scrollTimer = null;
                renderers.on('relocate', () => {
                    toldStart = foliateView.renderer.start;
                });
                renderers.on('scroll', () => {
                    clearTimeout(scrollTimer);
                    scrollTimer = setTimeout(() => {
                        const { renderer } = renditionRef.current ?? {};
                        if (renderer?.scrolled && !renderer.continuous && Math.abs(renderer.start - toldStart) > 1) {
                            scrollContainer(foliateView)?.dispatchEvent(new Event('scroll'));
                        }
                    }, 300);
                });

                // Extract navigation TOC if available from book structure
                if (foliateView.book?.toc) {
                    setNavigation(foliateView.book.toc);
                }

                // Apply initial layout settings
                animate(foliateView.renderer, true);
                applyLayoutSettingsRef.current();
                if (foliateView.renderer?.setStyles) {
                    foliateView.renderer.setStyles(cssStringRef.current);
                }

                // Display: the saved position, or where its text is now if the book changed, or the saved fraction
                // when neither works (foliate never reports a CFI that points elsewhere)
                let target;
                try {
                    target = await locatePosition(foliateView, res.data.book_progress ?? null);
                } catch (e) {
                    console.error("Could not check the saved position against the book:", e);
                    target = res.data.book_progress?.position ? { cfi: res.data.book_progress.position } : { fraction: 0 };
                }
                const savedCfi = target.cfi;
                const wantedNote = notesRes?.data?.find(note => String(note.id) === wantedNoteRef.current);
                if (wantedNote) {
                    target = { cfi: await locateNote(foliateView, wantedNote) };
                }
                // A section the server did not send looks like one without the text: the book would open near the saved
                // position, and save that place over it
                if (rangeReader.failure) {
                    throw rangeReader.failure;
                }
                const show = async place => {
                    await foliateView.goTo(place);
                    // The reader can ask for another place meanwhile (an entry of the contents), which wins
                    while (navigationRef.current) {
                        await navigationRef.current.ended.catch(() => {});
                    }
                };
                // Not goToFraction(), which throws when the section cannot be loaded
                await show(target.cfi ?? (target.fraction > 0 ? { fraction: target.fraction } : 0));

                // foliate only logs a section it cannot load, and reports a location once it displays one. If the
                // section is damaged the book opens on the next one that works; not if the server did not answer,
                // because the saved position would be replaced
                const { sections } = foliateView.book;
                const wanted = foliateView.resolveNavigation(target.cfi ?? { fraction: target.fraction ?? 0 })?.index ?? 0;
                const others = [...sections.keys()].filter(index => index !== wanted && sections[index].linear !== 'no');
                for (const index of [...others.filter(index => index > wanted), ...others.filter(index => index < wanted)]) {
                    if (!active || foliateView.lastLocation || rangeReader.failure) {
                        break;
                    }
                    await show(index);
                }
                if (!active) {
                    return;
                }
                if (!foliateView.lastLocation) {
                    throw rangeReader.failure ?? new Error("None of its pages can be displayed.");
                }

                if (wantedNote) {
                    atNoteRef.current = true;
                    turnsSinceJumpRef.current = 0;
                    setJumpOrigin(savedCfi ? { position: savedCfi, page: res.data.book_progress.current + 1 } : null);
                    // Loading the page again goes to the saved position
                    setSearchParams({}, { replace: true });
                }

                repairAnnotations();

                isRendering.current = false;
                setLoading(false);
            })
            .catch(err => {
                if (!active) {
                    return;
                }
                console.error("Failed to load book:", err);
                isRendering.current = false;
                disposeView();
                setOpenError({ kind: openErrorKind(err), detail: err.response?.data?.detail || err.message });
                setLoading(false);
            });

        return () => {
            active = false;
            stopListening();
            disposeView();
            isRendering.current = false;
        };
    }, [bookId, attempt]); // Depend strictly on bookId (and "Try again") to prevent infinite loop

    /**
     * Handle size, margin and layout updates dynamically
     */
    React.useEffect(() => {
        applyLayoutSettings();
    }, [
        settings[GAP], settings[WIDTH], settings[LAYOUT],
        // The room for two columns is counted in characters
        settings[FONT], settings[FONT_SIZE],
        applyLayoutSettings
    ]);

    // The preference about the animations can change with the book open
    const reducedMotion = useMediaQuery(REDUCED_MOTION);
    React.useEffect(() => {
        if (renditionRef.current?.renderer) {
            animate(renditionRef.current.renderer, true);
        }
    }, [reducedMotion]);

    // The window has changed, or the phone has been turned
    React.useEffect(() => {
        if (!viewerRef.current) {
            return;
        }
        const observer = new ResizeObserver(() => applyLayoutSettingsRef.current());
        observer.observe(viewerRef.current);
        return () => observer.disconnect();
    }, [openError]);

    /**
     * Handle theme/style changes on the fly
     */
    React.useEffect(() => {
        updateThemeStyles();
    }, [
        theme,
        settings[FONT],
        settings[FONT_SIZE],
        settings[FORCE_FONT],
        settings[FORCE_FONT_SIZE],
        settings[FORCE_TEXT_COLOR],
        settings[JUSTIFY],
        settings[BIONIC_READING],
        settings[SPACING],
        colorBgElevated,
        colorText,
        colorLink,
        colorLinkHover,
        updateThemeStyles
    ]);

    /**
     * Applies "Bionic reading" to the section shown when it is switched or its strength changes (the next ones get it as
     * they load), and goes back to the same place: the lines break elsewhere, and the ranges foliate keeps no longer hold once the text
     * is split. Switched off, the theme CSS above has already taken the bold away.
     */
    const applyBionicReading = React.useCallback(async () => {
        const view = renditionRef.current;
        const contents = view?.renderer && !view.isFixedLayout ? view.renderer.getContents() : [];
        if (contents.length === 0) {
            return;
        }
        const place = holdPlace();

        clearActiveSelections();
        // The continuous scroll keeps its line where it is on the screen, but this puts other nodes in its place
        const line = view.renderer.getLine?.() ?? null;
        const lineCfi = line && view.getCFI(line.index, line.range);
        if (settingsRef.current[BIONIC_READING]) {
            const { percent } = BIONIC_STRENGTHS[settingsRef.current[BIONIC_STRENGTH]];
            contents.forEach(({ doc }) => wrapShownWordStarts(doc, percent));
        }
        if (line) {
            const { doc } = contents.find(({ index }) => index === line.index);
            view.renderer.holdLine(view.resolveCFI(lineCfi).anchor(doc));
        } else {
            // First the place, then the new layout, which keeps to it
            if (place) {
                await returnTo(place);
            }
            view.renderer.render?.();
        }

        // Drawn again on the new text
        if (annotationsReadyRef.current) {
            notesRef.current.filter(note => !note.lost).forEach(note => renderNoteAnnotation(note));
            bookmarksRef.current.filter(bookmark => !bookmark.lost).forEach(bookmark => renderBookmarkAnnotation(bookmark));
        }
        matchesRef.current.forEach(({ cfi }) => view.addAnnotation({ value: SEARCH_PREFIX + cfi }));
    }, [clearActiveSelections, renderNoteAnnotation, renderBookmarkAnnotation, holdPlace, returnTo]);

    React.useEffect(() => {
        applyBionicReading().catch(e => console.error("Could not change bionic reading:", e));
    }, [settings[BIONIC_READING], settings[BIONIC_STRENGTH], applyBionicReading]);

    /**
     * Flush/save position immediately to backend
     */
    const flushPositionUpdate = React.useCallback(() => {
        const pending = pendingLocationRef.current;
        if (!pending || !pending.position) {
            return;
        }

        const update = settingsRef.current[UPDATE_LAST_READ];
        console.debug("Flushing position update to backend:", pending);

        apiRef.current
            .withErrorHandling()
            .books()
            .updatePosition(bookId, pending.position, pending.current, pending.total, pending.fraction, update, pending.anchor)
            .then(() => {
                console.debug("Position flush completed!");
                // Clear pending location if it hasn't changed in the meantime
                if (pendingLocationRef.current === pending) {
                    pendingLocationRef.current = null;
                }
            })
            .catch(err => {
                console.error("Failed to flush position:", err);
            });
    }, [bookId]);

    /**
     * Debounced position update + guaranteed flush on unmount and page exit
     */
    React.useEffect(() => {
        // Only a location reported by the open book: saving the one read from the server back would clear its text
        // anchor and count as a reading, even when the book did not open
        if (!location.position || location.displayedBook !== bookId || loading || atNoteRef.current) {
            return;
        }

        // Record the latest location as pending
        pendingLocationRef.current = location;

        // Debounce update during active reading
        const timer = setTimeout(() => {
            flushPositionUpdate();
        }, 800);

        return () => {
            clearTimeout(timer);
        };
    }, [location, loading, bookId, flushPositionUpdate]);

    /**
     * Handle browser tab close, window reload or external navigation
     */
    React.useEffect(() => {
        const handlePageHide = () => {
            const pending = pendingLocationRef.current;
            if (!pending || !pending.position) {
                return;
            }

            const update = settingsRef.current[UPDATE_LAST_READ];
            const payload = JSON.stringify({
                position: pending.position,
                current: pending.current,
                total: pending.total,
                fraction: pending.fraction,
                update: update,
                ...(pending.anchor ?? {}),
            });

            // Get exact endpoint from BackendApi helper
            const endpoint = apiRef.current.books().updatePositionUrl(bookId);

            // sendBeacon does not support PUT, so fetch with keepalive: true is used to match axiosInstance.put
            fetch(endpoint, {
                method: 'PUT',
                headers: { 'Content-Type': 'application/json' },
                body: payload,
                keepalive: true,
            }).catch(() => {});
        };

        // Listen for browser close or navigation away from page
        window.addEventListener('pagehide', handlePageHide);

        return () => {
            window.removeEventListener('pagehide', handlePageHide);
            // Flush any remaining unsaved location when navigating inside the SPA
            flushPositionUpdate();
        };
    }, [bookId, flushPositionUpdate]);

    /**
     * Clear all active search highlights on Foliate
     */
    const clearSearchHighlights = React.useCallback(() => {
        const view = renditionRef.current;
        if (!view) {
            return;
        }

        view.clearSearch();
        matchesRef.current.filter(({ index }) => index !== undefined)
            .forEach(({ cfi }) => view.deleteAnnotation({ value: SEARCH_PREFIX + cfi }));
        matchesRef.current = [];
    }, []);

    // The last search asked for: the one still running stops when it is no longer this one
    const searchRef = React.useRef(null);

    /**
     * Search a string inside the book
     * @param value the string to search
     * @param all true to search inside all the book, false to search only inside the current chapter, as the contents
     *     have it (utils/bookChapters.js)
     * @returns {Promise<*[]>}
     */
    const search = React.useCallback(async (value, all = true) => {
        const view = renditionRef.current;
        if (!view) {
            return [];
        }

        // Clear previous highlights before starting a new search, which ends the one in progress
        clearSearchHighlights();
        const thisSearch = {};
        searchRef.current = thisSearch;

        // When search value is empty, exit
        if (!value || !value.trim()) {
            return [];
        }

        const query = value.trim();
        const results = [];

        try {
            if (!all) {
                for (const [position, { index, acceptNode }] of chapterFiles(view, chapter).entries()) {
                    // The next files can be of the entries inside the chapter
                    const label = (position > 0 && view.getProgressOf(index).tocItem?.label) || (chapter?.label ?? 'Match');
                    for await (const { cfi, excerpt } of view.search({ query, index, acceptNode, draw: drawMatch })) {
                        if (searchRef.current !== thisSearch) {
                            // foliate has already drawn this match: take it away, but not one that the new search found
                            if (cfi && !matchesRef.current.some(match => match.cfi === cfi)) {
                                view.deleteAnnotation({ value: SEARCH_PREFIX + cfi });
                            }
                            return [];
                        }
                        if (cfi) {
                            matchesRef.current.push({ cfi, index });
                            results.push({ cfi, excerpt: `${excerpt.pre}${excerpt.match}${excerpt.post}`, chapter: { label } });
                        }
                    }
                }
                // The search of each file has taken away the outlines of the one before
                matchesRef.current.forEach(({ cfi }) => view.addAnnotation({ value: SEARCH_PREFIX + cfi }));
                return results;
            }

            const searchIterator = view.search({ query, draw: drawMatch });

            if (!searchIterator) {
                return [];
            }

            for await (const result of searchIterator) {
                if (searchRef.current !== thisSearch) {
                    return [];
                }

                // Ignore progress chunks ({ progress: 0.04... })
                if (!result || !result.subitems || !Array.isArray(result.subitems)) {
                    continue;
                }

                const sectionLabel = result.label || null;

                matchesRef.current.push(...result.subitems.filter(item => item?.cfi).map(item => ({ cfi: item.cfi })));

                for (const item of result.subitems) {
                    if (!item || !item.cfi) {
                        continue;
                    }

                    // Extract pre, match, post from the item.excerpt object
                    const pre = item.excerpt?.pre ?? '';
                    const match = item.excerpt?.match ?? query;
                    const post = item.excerpt?.post ?? '';

                    // Construct a single plain string for react-highlight-words
                    const excerptString = `${pre}${match}${post}`;

                    // Resolve chapter label from section label
                    const chapterLabel = sectionLabel || (chapter?.label ?? 'Match');

                    results.push({
                        cfi: item.cfi,
                        excerpt: excerptString || match,
                        chapter: { label: chapterLabel }
                    });
                }
            }
        } catch (err) {
            console.error("Search error in foliate-js:", err);
        }
        return results;
    }, [chapter, clearSearchHighlights]);

    const barsClass = !barsOver ? '' : barsShown || loading ? 'book-bar-over' : 'book-bar-over book-bar-hidden';

    if (openError) {
        return <>
            <title>{title || "Book"}</title>
            <BookOpenError error={openError} title={title} onRetry={() => setAttempt(count => count + 1)}/>
        </>;
    }

    return (
        <BookContext value={{
            title, setTitle,
            navigation, setNavigation,
            chapter, setChapter,
            section, setSection,
            timeLeft,
            location, setLocation,
            navigateTo, search,
            ready: !loading, rtl,
            turnLeft, turnRight, turnPage,
            pageLayout, barsClass,
            seekToFraction, seekToPage, setSliding,
            jumpOrigin, jumpBack, dismissJumpBack,
            contentsDrawerOpen, setContentsDrawerOpen,
            settingsDrawerOpen, setSettingsDrawerOpen,
            bookmarks, addBookmark, deleteBookmark, openBookmarkModal,
            bookmarkPickMode, setBookmarkPickMode,
            notes: notesInReadingOrder, deleteNote, setNoteModal,
        }}>
            <title>{title}</title>
            <BookHeader/>

            <SelectionFloatingMenu
                selectionMenu={selectionMenu}
                bookmarkPickMode={bookmarkPickMode}
                setBookmarkPickMode={setBookmarkPickMode}
                onQuickHighlight={quickHighlight}
                onOpenNoteModal={openNoteModalFromSelection}
                onBookmarkSelection={() => {
                    const snippet = `«${selectionMenu.text.slice(0, 65)}${selectionMenu.text.length > 65 ? '…' : ''}»`;
                    addBookmark(snippet, selectionMenu.cfi, selectionSourceRef.current);
                    clearActiveSelections();
                }}
                onCopySelection={() => {
                    navigator.clipboard.writeText(selectionMenu.text).then(() => {
                        message.success("Copied to clipboard");
                    });
                    clearActiveSelections();
                }}
                onTranslateSelection={() => {
                    const url = `https://translate.google.com/?sl=auto&tl=it&text=${encodeURIComponent(selectionMenu.text)}&op=translate`;
                    window.open(url, '_blank', 'noopener,noreferrer');
                    clearActiveSelections();
                }}
                onCloseMenu={clearActiveSelections}
            />

            <BookBody loading={loading} viewerRef={viewerRef} ignorePointer={sliding}/>
            <BookFooter/>

            <ImageViewModal
                open={imageModal.open}
                src={imageModal.src}
                alt={imageModal.alt}
                onClose={() => setImageModal({ open: false, src: '', alt: '' })}
            />

            <BookmarkModal
                bookmarkModal={bookmarkModal}
                setBookmarkModal={setBookmarkModal}
                onSave={saveBookmarkModal}
                onDelete={deleteBookmark}
            />

            <NoteModal
                noteModal={noteModal}
                setNoteModal={setNoteModal}
                onSave={saveNoteModal}
                onDelete={deleteNote}
            />
        </BookContext>
    );
}
