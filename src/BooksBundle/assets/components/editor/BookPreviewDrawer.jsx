import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { PREVIEW_READER_THEME, useStoredFlag } from "@BooksBundle/components/editor/editorPrefs";
import { useReaderThemeCss } from "@BooksBundle/components/editor/readerTheme";
import { injectStylesheetToDoc } from "@BooksBundle/utils/bookThemeCss";
import { EPUB } from "@foliate/epub.js";
import "@foliate/view.js";
import "@BooksBundle/styles/editor.css";
import { BgColorsOutlined, LeftOutlined, RightOutlined } from "@ant-design/icons";
import { Alert, Button, Drawer, Flex, Spin, Tooltip, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * The whole book "as the reader shows it" (README §6.7): foliate, as in the reader, but on the working copy. Its
 * loader reads the files as they are (GET …/editor/files/{path}): foliate reads encryption.xml and de-obfuscates the
 * fonts itself, so it must not get them de-obfuscated twice.
 *
 * Built again at each opening (a few tens of milliseconds), at the section of the page shown in the editor: a CFI
 * would not survive the edits, the section does.
 *
 * **Reader theme** (the same switch as the page preview's, remembered by the browser): as in the reader, foliate's
 * renderer gets the reader's style sheet (setStyles) and each section gets it once loaded (injectStylesheetToDoc).
 * Switching it, or a change of the reader settings in another tab, builds the preview again at the section shown.
 *
 * @param {boolean} open
 * @param {() => void} onClose
 * @param {number|string} bookId
 * @param {Array} files the files of the editor state (their sizes for the loader)
 * @param {?string} startPath the page to start at, when it is in the spine
 */
export default function BookPreviewDrawer({ open, onClose, bookId, files, startPath }) {
    const api = useBackendApi();
    const containerRef = React.useRef(null);
    const viewRef = React.useRef(null);
    // Each opening gets a number: a build still running when the drawer closes (or opens again) stops there
    const openingRef = React.useRef(0);
    const [loading, setLoading] = React.useState(false);
    const [error, setError] = React.useState(null);
    const [location, setLocation] = React.useState(null);
    const [readerTheme, setReaderTheme] = useStoredFlag(PREVIEW_READER_THEME, false);
    const { css: themeCss, background: themeBackground } = useReaderThemeCss();
    // What a build reads: the theme of the moment it starts
    const themeRef = React.useRef(null);
    themeRef.current = readerTheme ? { css: themeCss, background: themeBackground } : null;
    // The section shown, where a new build starts
    const sectionRef = React.useRef(null);

    const removeView = React.useCallback(() => {
        viewRef.current?.close?.();
        viewRef.current?.remove();
        viewRef.current = null;
    }, []);

    // Builds the preview at a section (its index), or at startPath when there is none
    const build = React.useCallback(sectionIndex => {
        const opening = ++openingRef.current;
        removeView();
        const container = containerRef.current;
        if (!container) {
            return;
        }
        // As the server finds a file: the same name, else in Unicode NFC, else in another letter case
        const fold = name => name.normalize("NFC").toLowerCase();
        const sizes = new Map(files.map(file => [file.path, file.size]));
        const folded = new Map(files.map(file => [fold(file.path), file.size]));
        const sizeOf = name => sizes.get(name) ?? folded.get(fold(name));
        const fileUrl = name => api.editor().fileUrl(bookId, name);
        // foliate also asks for optional files (META-INF/com.apple.ibooks.display-options.xml...): only the files of
        // the book are requested, the others are null at once
        const loader = {
            loadText: name => sizeOf(name) !== undefined ? fetch(fileUrl(name)).then(res => res.ok ? res.text() : null) : Promise.resolve(null),
            loadBlob: name => sizeOf(name) !== undefined ? fetch(fileUrl(name)).then(res => res.ok ? res.blob() : null) : Promise.resolve(null),
            getSize: name => sizeOf(name) ?? 0,
        };
        const theme = themeRef.current;
        setLoading(true);
        setError(null);
        (async () => {
            const book = await new EPUB(loader).init();
            if (opening !== openingRef.current) {
                return;
            }
            const view = document.createElement("foliate-view");
            view.style.display = "block";
            view.style.width = "100%";
            view.style.height = "100%";
            container.appendChild(view);
            viewRef.current = view;
            view.addEventListener("relocate", event => {
                sectionRef.current = event.detail?.section?.current ?? sectionRef.current;
                setLocation(event.detail);
            });
            if (theme) {
                view.addEventListener("load", event => {
                    const doc = event.detail?.doc;
                    if (doc?.head) {
                        injectStylesheetToDoc(doc, theme.css, theme.background);
                    }
                });
            }
            await view.open(book);
            if (theme) {
                view.renderer?.setStyles?.(theme.css);
            }
            const index = sectionIndex ?? (startPath ? book.sections.findIndex(section => section.id === startPath) : -1);
            await view.goTo(index >= 0 ? index : 0);
        })().catch(e => {
            console.error("The book preview could not be built", e);
            if (opening === openingRef.current) {
                setError(e.message ?? String(e));
            }
        }).finally(() => {
            if (opening === openingRef.current) {
                setLoading(false);
            }
        });
    }, [api, bookId, files, startPath, removeView]);

    const afterOpenChange = React.useCallback(opened => {
        sectionRef.current = null;
        if (opened) {
            build(null);
        } else {
            ++openingRef.current;
            removeView();
            setLocation(null);
        }
    }, [build, removeView]);

    // The theme switched, or its settings changed while it is on: built again at the section shown
    const themeKey = readerTheme ? themeCss : null;
    const builtTheme = React.useRef(themeKey);
    React.useEffect(() => {
        if (builtTheme.current === themeKey) {
            return;
        }
        builtTheme.current = themeKey;
        if (open && viewRef.current) {
            build(sectionRef.current);
        }
    }, [themeKey, open, build]);

    // Arrow keys turn the pages while the preview is open
    React.useEffect(() => {
        if (!open) {
            return undefined;
        }
        const onKey = event => {
            if (event.key === "ArrowLeft") {
                viewRef.current?.goLeft();
            } else if (event.key === "ArrowRight") {
                viewRef.current?.goRight();
            }
        };
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, [open]);

    const section = location?.section;
    const label = location?.tocItem?.label;

    return <Drawer
        open={open}
        onClose={onClose}
        afterOpenChange={afterOpenChange}
        title="Book preview"
        extra={<Tooltip title={readerTheme ? "Reader theme: on (the reader's colours and settings)" : "Reader theme: off (the book's own style)"}>
            <Button
                type={readerTheme ? "primary" : "text"}
                ghost={readerTheme}
                icon={<BgColorsOutlined/>}
                onClick={() => setReaderTheme(!readerTheme)}
                aria-pressed={readerTheme}
                aria-label="Show the book with the reader theme"
            />
        </Tooltip>}
        placement="right"
        size="min(1100px, 100vw)"
        destroyOnHidden
        styles={{ body: { padding: 0, display: "flex", flexDirection: "column" } }}
        footer={<Flex justify="space-between" align="center" gap={8}>
            <Button icon={<LeftOutlined/>} onClick={() => viewRef.current?.goLeft()} aria-label="Previous page"/>
            <Text type="secondary" ellipsis style={{ minWidth: 0 }}>
                {label ?? ""}{section ? ` · section ${section.current + 1} of ${section.total}` : ""}
                {location?.fraction != null ? ` · ${Math.round(location.fraction * 100)}%` : ""}
            </Text>
            <Button icon={<RightOutlined/>} onClick={() => viewRef.current?.goRight()} aria-label="Next page"/>
        </Flex>}
    >
        {error && <Alert type="error" showIcon title="The book preview could not be built" description={error} style={{ margin: 16 }}/>}
        <Spin spinning={loading} classNames={{ root: "book-editor-preview-spin" }}>
            {/* A white page, as the book's own CSS expects, unless the reader theme is on */}
            <div ref={containerRef} style={{ height: "100%", background: readerTheme ? themeBackground : "#fff" }}/>
        </Spin>
    </Drawer>;
}
