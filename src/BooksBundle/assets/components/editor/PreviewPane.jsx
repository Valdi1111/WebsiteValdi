import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { baseName } from "@BooksBundle/components/editor/BookBrowser";
import { InfoCircleOutlined, ReloadOutlined } from "@ant-design/icons";
import { Button, Empty, Flex, Tooltip, Typography, theme } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * Whether a file can be shown in the preview: an XHTML or HTML page, or an SVG image
 */
export function isPreviewable(file) {
    return ["application/xhtml+xml", "text/html", "image/svg+xml"].includes(file?.media_type);
}

/**
 * The preview of one page of the book, as Sigil's Preview (README §6.7): an iframe on GET …/editor/preview/{path}.
 *
 * - The page loads its style sheets, images and fonts with its own relative URLs, which resolve to the same route
 *   (obfuscated fonts come de-obfuscated). XHTML is served as application/xhtml+xml, so a page that is not
 *   well-formed shows the browser's XML error, with its line and column.
 * - Sandboxed without scripts ("allow-same-origin" only, so this page can still read its scroll position); the
 *   route's CSP forbids scripts and plugins anyway.
 * - Reloaded after each write into the working copy (reloadToken), keeping its scroll position.
 *
 * Browser extensions that restyle pages (dark mode) also restyle this preview.
 *
 * @param {number|string} bookId
 * @param {?Object} file the previewed file (the last page shown, while a style sheet is being edited)
 * @param {number} reloadToken changes after each write
 */
export default function PreviewPane({ bookId, file, reloadToken }) {
    const api = useBackendApi();
    const { token } = theme.useToken();
    const iframeRef = React.useRef(null);
    // The position to restore once the page has loaded again; kept until then, so a second reload while the page
    // is still loading (several files written at once) does not take the 0 of a half-loaded page
    const scrollRef = React.useRef(null);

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

    const onLoad = React.useCallback(() => {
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
    }, []);

    if (!file) {
        return <Flex justify="center" align="center" style={{ height: "100%" }}>
            <Empty description="Open a page (XHTML) to preview it"/>
        </Flex>;
    }

    return <Flex vertical style={{ height: "100%" }}>
        <Flex gap={8} align="center" style={{ padding: "4px 8px", borderBottom: `${token.lineWidth}px ${token.lineType} ${token.colorSplit}` }}>
            <Text type="secondary" ellipsis style={{ flex: 1, minWidth: 0 }} title={file.path}>Preview · {baseName(file.path)}</Text>
            <Tooltip title="Browser extensions that restyle pages (dark mode) change this preview too.">
                <InfoCircleOutlined style={{ color: token.colorTextSecondary }}/>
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
            style={{ flex: 1, minHeight: 0, width: "100%", border: 0, background: "#fff" }}
        />
    </Flex>;
}
