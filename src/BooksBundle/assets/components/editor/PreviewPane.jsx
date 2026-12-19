import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { baseName } from "@BooksBundle/components/editor/BookBrowser";
import { PREVIEW_READER_THEME, PREVIEW_SYNC, useStoredFlag } from "@BooksBundle/components/editor/editorPrefs";
import { useReaderThemeCss } from "@BooksBundle/components/editor/readerTheme";
import { injectStylesheetToDoc } from "@BooksBundle/utils/bookThemeCss";
import { BgColorsOutlined, InfoCircleOutlined, ReloadOutlined, SyncOutlined } from "@ant-design/icons";
import { Button, Empty, Flex, Tooltip, Typography, theme } from "antd";
import React from "react";

const { Text } = Typography;

/** How long the element of the cursor stays outlined in the preview (ms) */
const HIGHLIGHT_TIME = 900;

/**
 * Whether a file can be shown in the preview: an XHTML or HTML page, or an SVG image
 */
export function isPreviewable(file) {
    return ["application/xhtml+xml", "text/html", "image/svg+xml"].includes(file?.media_type);
}

/**
 * The document shown in the iframe, or null when there is none to work with: not loaded yet, not readable, or the
 * browser's XML error page (a page that is not well-formed)
 */
function previewDocument(iframe) {
    try {
        const doc = iframe?.contentDocument;
        if (!doc?.documentElement || doc.getElementsByTagName("parsererror").length > 0) {
            return null;
        }
        return doc;
    } catch {
        return null;
    }
}

/**
 * Whether the iframe still shows the page it was given (src), not another page reached by a link in the preview: the
 * cursor of a tab only says something about its own page
 */
function showsItsPage(iframe, doc) {
    try {
        return new URL(iframe.src, window.location.href).pathname === doc.location.pathname;
    } catch {
        return false;
    }
}

/**
 * The elements of the page in document order, as the editor counts its start tags (see elementIndex.js): the style
 * sheet of the reader theme, which this component adds to the page, is not one of them
 */
function elementsOf(doc) {
    const themeStyle = doc.getElementById("epub-dynamic-theme");
    return Array.prototype.filter.call(doc.getElementsByTagName("*"), element => element !== themeStyle);
}

/**
 * The preview of one page of the book, as Sigil's Preview (README §6.7): an iframe on GET …/editor/preview/{path}.
 *
 * - The page loads its style sheets, images and fonts with its own relative URLs, which resolve to the same route
 *   (obfuscated fonts come de-obfuscated). XHTML is served as application/xhtml+xml, so a page that is not
 *   well-formed shows the browser's XML error, with its line and column.
 * - Sandboxed without scripts ("allow-same-origin" only, so this page can still read and change its document: the
 *   scroll position, the reader theme, the sync); the route's CSP forbids scripts and plugins anyway.
 * - Reloaded after each write into the working copy (reloadToken), keeping its scroll position.
 * - **Reader theme** (off by default, remembered by the browser): the style sheet the reader puts over each section
 *   (README §5.3) is added to the page after each load, with the site's colours and this browser's reader settings.
 * - **Sync** (on by default, remembered by the browser), like Sigil: the element at the cursor of the page's tab
 *   (syncTarget, from the page) is scrolled into view when it is out of it, and outlined for a moment; after a
 *   reload, the page goes back to it. A click in the page tells the editor which element it was (onElementClick), so
 *   that the cursor goes to its start tag. Elements are found by their position in document order (elementIndex.js).
 *
 * Browser extensions that restyle pages (dark mode) also restyle this preview.
 *
 * @param {number|string} bookId
 * @param {?Object} file the previewed file (the last page shown, while a style sheet is being edited)
 * @param {number} reloadToken changes after each write
 * @param {?{path: string, index: number, name: string, nonce: number}} [syncTarget] the element at the cursor
 * @param {(path: string, index: number, name: string) => void} [onElementClick] an element was clicked (Sync on)
 */
export default function PreviewPane({ bookId, file, reloadToken, syncTarget = null, onElementClick }) {
    const api = useBackendApi();
    const { token } = theme.useToken();
    const iframeRef = React.useRef(null);
    // The position to restore once the page has loaded again; kept until then, so a second reload while the page
    // is still loading (several files written at once) does not take the 0 of a half-loaded page
    const scrollRef = React.useRef(null);
    const [readerTheme, setReaderTheme] = useStoredFlag(PREVIEW_READER_THEME, false);
    const [sync, setSync] = useStoredFlag(PREVIEW_SYNC, true);
    const { css: themeCss, background: themeBackground } = useReaderThemeCss();

    // What the listeners of the page's document read: they are added once per load
    const latest = React.useRef({});
    latest.current = { file, sync, syncTarget, onElementClick, readerTheme, themeCss, themeBackground };

    const reload = React.useCallback(() => {
        const frameWindow = iframeRef.current?.contentWindow;
        if (!frameWindow) {
            return;
        }
        try {
            scrollRef.current ??= { x: frameWindow.scrollX, y: frameWindow.scrollY };
            frameWindow.location.reload();
        } catch {
            // A page that could not be read (an error page): load it again from its URL
            iframeRef.current.src = iframeRef.current.src;
        }
    }, []);

    // Reload after a write, not when the page changes (a new src loads it)
    const firstToken = React.useRef(reloadToken);
    React.useEffect(() => {
        if (reloadToken !== firstToken.current) {
            reload();
        }
    }, [reloadToken, reload]);

    // A new page starts at its top
    React.useEffect(() => {
        scrollRef.current = null;
    }, [file?.path]);

    // The reader's style sheet over the page: added (or replaced) after each load and when the settings change. A
    // page without <head> (an SVG image) gets none
    const applyTheme = React.useCallback(() => {
        const doc = previewDocument(iframeRef.current);
        const { readerTheme: on, themeCss: css, themeBackground: background } = latest.current;
        if (on && doc?.head) {
            injectStylesheetToDoc(doc, css, background);
        }
    }, []);

    // Shows the element of the cursor: scrolled to when out of view (or always, after a reload when the page went
    // back to its old position), and outlined for a moment when asked
    const highlightTimer = React.useRef(null);
    // The element outlined now, with its own outline to put back: {element, before, priority}
    const outlined = React.useRef(null);
    const unoutline = React.useCallback(() => {
        clearTimeout(highlightTimer.current);
        const current = outlined.current;
        outlined.current = null;
        if (current?.before) {
            current.element.style.setProperty("outline", current.before, current.priority);
        } else {
            current?.element.style.removeProperty("outline");
        }
    }, []);
    const reveal = React.useCallback((target, { highlight }) => {
        const doc = previewDocument(iframeRef.current);
        if (!doc || !target || !showsItsPage(iframeRef.current, doc)) {
            return;
        }
        let element = elementsOf(doc)[target.index];
        // In any letter case: a page served as HTML has its names in upper case
        if (!element || element.nodeName.toLowerCase() !== target.name.toLowerCase()) {
            return;
        }
        // An element that is not drawn (in <head>, hidden): its nearest drawn ancestor, if any is in <body>
        while (element && element.getClientRects().length === 0) {
            element = element.parentElement;
        }
        if (!element || element === doc.documentElement || element === doc.body) {
            return;
        }
        const rect = element.getBoundingClientRect();
        const height = doc.defaultView?.innerHeight ?? 0;
        if (rect.bottom < 0 || rect.top > height) {
            element.scrollIntoView({ block: "center" });
        }
        if (highlight && element.style) {
            // The element outlined before gets its own outline back first
            unoutline();
            outlined.current = {
                element,
                before: element.style.getPropertyValue("outline"),
                priority: element.style.getPropertyPriority("outline"),
            };
            element.style.setProperty("outline", `2px solid ${token.colorPrimary}`, "important");
            highlightTimer.current = setTimeout(unoutline, HIGHLIGHT_TIME);
        }
    }, [token.colorPrimary, unoutline]);

    React.useEffect(() => unoutline, [unoutline]);

    // The cursor moved to another element of this page
    React.useEffect(() => {
        if (sync && syncTarget && syncTarget.path === file?.path) {
            reveal(syncTarget, { highlight: true });
        }
    }, [sync, syncTarget, file?.path, reveal]);

    // A click in the page: the cursor goes to the element clicked
    const onClick = React.useCallback(event => {
        const { file: shown, sync: on, onElementClick: notify } = latest.current;
        const doc = event.currentTarget;
        let element = event.target;
        if (element?.nodeType !== 1) {
            element = element?.parentElement ?? null;
        }
        if (!on || !notify || !shown || !element || !showsItsPage(iframeRef.current, doc)) {
            return;
        }
        const index = elementsOf(doc).indexOf(element);
        if (index >= 0) {
            notify(shown.path, index, element.nodeName);
        }
    }, []);

    const onLoad = React.useCallback(() => {
        applyTheme();
        const doc = previewDocument(iframeRef.current);
        doc?.addEventListener("click", onClick);
        const position = scrollRef.current;
        // Once: a link followed inside the preview opens its page at the top
        scrollRef.current = null;
        if (position) {
            try {
                iframeRef.current?.contentWindow?.scrollTo(position.x, position.y);
            } catch {
                // Not readable: nothing to restore
            }
        }
        // After a reload, the page goes to the element of the cursor if the old position does not show it
        const { sync: on, syncTarget: target, file: shown } = latest.current;
        if (on && target && target.path === shown?.path) {
            reveal(target, { highlight: false });
        }
    }, [applyTheme, onClick, reveal]);

    // The theme switched on or its settings changed: applied to the page shown. Switched off: the page loads again
    // without it (whatever the theme changed in the document goes with it)
    const themeShown = React.useRef(readerTheme);
    React.useEffect(() => {
        if (readerTheme) {
            applyTheme();
        } else if (themeShown.current) {
            reload();
        }
        themeShown.current = readerTheme;
    }, [readerTheme, themeCss, applyTheme, reload]);

    if (!file) {
        return <Flex justify="center" align="center" style={{ height: "100%" }}>
            <Empty description="Open a page (XHTML) to preview it"/>
        </Flex>;
    }

    return <Flex vertical style={{ height: "100%" }}>
        <Flex gap={4} align="center" style={{ padding: "4px 8px", borderBottom: `${token.lineWidth}px ${token.lineType} ${token.colorSplit}` }}>
            <Text type="secondary" ellipsis style={{ flex: 1, minWidth: 0 }} title={file.path}>Preview · {baseName(file.path)}</Text>
            <Tooltip title="Browser extensions that restyle pages (dark mode) change this preview too.">
                <InfoCircleOutlined style={{ color: token.colorTextSecondary, marginRight: 4 }}/>
            </Tooltip>
            <Tooltip title={sync ? "Sync with the cursor: on (a click in the preview moves the cursor there)" : "Sync with the cursor: off"}>
                <Button
                    size="small"
                    type={sync ? "primary" : "text"}
                    ghost={sync}
                    icon={<SyncOutlined/>}
                    onClick={() => setSync(!sync)}
                    aria-pressed={sync}
                    aria-label="Sync the preview with the cursor"
                />
            </Tooltip>
            <Tooltip title={readerTheme ? "Reader theme: on (the reader's colours and settings)" : "Reader theme: off (the book's own style)"}>
                <Button
                    size="small"
                    type={readerTheme ? "primary" : "text"}
                    ghost={readerTheme}
                    icon={<BgColorsOutlined/>}
                    onClick={() => setReaderTheme(!readerTheme)}
                    aria-pressed={readerTheme}
                    aria-label="Show the page with the reader theme"
                />
            </Tooltip>
            <Tooltip title="Reload">
                <Button size="small" type="text" icon={<ReloadOutlined/>} onClick={reload} aria-label="Reload the preview"/>
            </Tooltip>
        </Flex>
        <iframe
            ref={iframeRef}
            key={file.path}
            title={`Preview of ${file.path}`}
            src={api.editor().previewUrl(bookId, file.path)}
            sandbox="allow-same-origin"
            onLoad={onLoad}
            style={{ flex: 1, minHeight: 0, width: "100%", border: 0, background: readerTheme ? themeBackground : "#fff" }}
        />
    </Flex>;
}
