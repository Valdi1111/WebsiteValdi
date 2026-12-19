import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import CodeEditor from "@CoreBundle/components/code-editor/CodeEditor";
import { EditorView } from "@uiw/react-codemirror";
import { Alert, App, Button, Flex, Skeleton, Space } from "antd";
import React from "react";

/** Pause in the typing after which the buffer is written into the working copy (as Sigil's Preview refresh) */
const AUTOSAVE_DELAY = 1000;

/**
 * The ETag of a response: the sha1 of the content. A compressing proxy changes the header (Caddy sends
 * "<sha1>-zstd"), so only the sha1 is kept.
 */
function etagOf(headers) {
    const value = String(headers?.etag ?? "");
    return value.match(/[0-9a-f]{40}/)?.[0] ?? (value.replace(/^W\//, "").replace(/"/g, "") || null);
}

/**
 * The text of a file as CodeMirror holds it (line breaks as "\n", no byte order mark), and what is needed to write
 * it back as the file was: its byte order mark and its line breaks ("\r\n" when it has any). utf8 is false when
 * the bytes are not valid UTF-8 (the editor then shows the file read-only).
 *
 * @param {ArrayBuffer} buffer
 * @returns {{text: string, utf8: boolean, bom: boolean, crlf: boolean}}
 */
function decode(buffer) {
    const bytes = new Uint8Array(buffer);
    const bom = bytes.length >= 3 && bytes[0] === 0xEF && bytes[1] === 0xBB && bytes[2] === 0xBF;
    let text;
    let utf8 = true;
    try {
        text = new TextDecoder("utf-8", { fatal: true }).decode(buffer);
    } catch {
        text = new TextDecoder("utf-8").decode(buffer);
        utf8 = false;
    }
    return { text: text.replace(/\r\n?/g, "\n"), utf8, bom, crlf: text.includes("\r\n") };
}

/**
 * The text to write: CodeMirror's text with the line breaks and the byte order mark the file had
 */
function encode(text, format) {
    return (format.bom ? "\uFEFF" : "") + (format.crlf ? text.replace(/\n/g, "\r\n") : text);
}

/**
 * A text file of the working copy in CodeMirror, written back into the working copy by itself:
 * - 1 s after the typing stops, on Ctrl+S, and whenever the page flushes the buffers (before Save, Close, closing
 *   the tab);
 * - one write in flight at a time: each write sends the ETag the previous one returned (If-Match), so the editor
 *   never conflicts with itself;
 * - a 409 (the file was changed in another tab) stops the writes: "Reload" takes the server's version (the changes
 *   of this tab are lost), "Overwrite" writes this tab's version over it;
 * - a file whose bytes are not UTF-8 opens read-only (the editor would write it back as UTF-8);
 * - Windows line breaks ("\r\n") and a byte order mark are kept: CodeMirror works with "\n", the write puts
 *   them back;
 * - a tab closed, or the page left inside the site, writes what was not written yet (drop() first, after a
 *   Discard);
 * - reload() takes the server's version again (after a change made on the server, see runChange in BookEdit); the
 *   same version with nothing typed since changes nothing;
 * - jump puts the cursor on a line and column (the problems panel, a search result: openAt in BookEdit).
 *
 * The page registers flush(), hasPending(), drop() and reload() of every open file (registerBuffer), and gets each
 * write status (onStatus: "saved", "pending", "saving", "conflict", "error") and each successful write (onWritten).
 *
 * @param {number|string} bookId
 * @param {{path: string, media_type: string}} file
 * @param {(path: string, buffer: ?{flush: () => Promise<void>, hasPending: () => boolean, drop: () => void, reload: () => Promise<void>}) => void} registerBuffer
 * @param {(path: string, status: string) => void} onStatus
 * @param {(path: string) => void} onWritten
 * @param {?{line?: number, column?: number, nonce: number}} [jump] where to put the cursor (lines and columns from 1,
 *   the column in characters); a new nonce jumps again to the same place
 * @param {Array} [extensions] more CodeMirror extensions (one array for every render)
 * @param {(path: string, view: ?EditorView) => void} [onView] gives the CodeMirror view of this file once it exists
 *   (a new one after each reload), and null when it goes away
 */
export default function TextFileEditor({ bookId, file, registerBuffer, onStatus, onWritten, jump = null, extensions, onView }) {
    const api = useBackendApi();
    const { message } = App.useApp();
    const [loaded, setLoaded] = React.useState(null);
    const [error, setError] = React.useState(null);
    const [status, setStatus] = React.useState("saved");
    // A new key remounts CodeMirror with the reloaded text (it keeps its own document otherwise)
    const [version, setVersion] = React.useState(0);

    const latestRef = React.useRef(null);
    const savedRef = React.useRef(null);
    const etagRef = React.useRef(null);
    const chainRef = React.useRef(Promise.resolve());
    const timerRef = React.useRef(null);
    const statusRef = React.useRef("saved");
    // The byte order mark and line breaks of the file, put back at each write
    const formatRef = React.useRef({ bom: false, crlf: false });
    // After a Discard nothing is written any more
    const droppedRef = React.useRef(false);
    // The CodeMirror view of this version of the text (a reload makes a new one)
    const [view, setView] = React.useState(null);

    // The page keeps the view of each open file: the cursor, for the preview's sync and the tools that work at the
    // cursor (EditorContext.getView)
    React.useEffect(() => {
        if (!onView || !view) {
            return undefined;
        }
        onView(file.path, view);
        return () => onView(file.path, null);
    }, [onView, file.path, view]);

    const changeStatus = React.useCallback(next => {
        statusRef.current = next;
        setStatus(next);
        onStatus?.(file.path, next);
    }, [file.path, onStatus]);

    const load = React.useCallback(() => {
        setError(null);
        return api.editor().readFile(bookId, file.path).then(res => {
            // The text the tab already shows, with nothing typed since: no new CodeMirror (which would lose the
            // cursor and the undo history), as after a change of the server that did not touch this file
            if (etagRef.current !== null && etagOf(res.headers) === etagRef.current && latestRef.current === savedRef.current) {
                return;
            }
            const { text, utf8, bom, crlf } = decode(res.data);
            formatRef.current = { bom, crlf };
            latestRef.current = text;
            savedRef.current = text;
            etagRef.current = etagOf(res.headers);
            setLoaded({ text, utf8 });
            setVersion(v => v + 1);
            changeStatus("saved");
        }, err => {
            setError(err.response?.status === 404 ? "The file is not in the book any more." : (err.message ?? "The file could not be loaded."));
        });
    }, [api, bookId, file.path, changeStatus]);

    React.useEffect(() => {
        load();
        return () => clearTimeout(timerRef.current);
    }, [load]);

    // One write: the latest text, with the ETag of the previous write
    const write = React.useCallback(() => {
        const text = latestRef.current;
        if (text === null || text === savedRef.current || droppedRef.current) {
            return Promise.resolve();
        }
        // Not written until the user chose: a Save must not go on without it
        if (statusRef.current === "conflict") {
            return Promise.reject(new Error(`"${file.path}" was changed elsewhere: reload it or overwrite it first.`));
        }
        changeStatus("saving");
        return api.editor().writeFile(bookId, file.path, encode(text, formatRef.current), etagRef.current).then(res => {
            etagRef.current = res.data.etag;
            savedRef.current = text;
            changeStatus(latestRef.current === text ? "saved" : "pending");
            onWritten?.(file.path);
        }, err => {
            if (err.response?.status === 409) {
                changeStatus("conflict");
            } else {
                changeStatus("error");
                message.error(err.response?.data?.detail ?? `"${file.path}" could not be saved.`);
            }
            throw err;
        });
    }, [api, bookId, file.path, changeStatus, onWritten, message]);

    // Writes now, after the write in flight if any; resolves once the text of this moment is in the working copy
    const flush = React.useCallback(() => {
        clearTimeout(timerRef.current);
        chainRef.current = chainRef.current.catch(() => {}).then(write);
        return chainRef.current;
    }, [write]);

    const hasPending = React.useCallback(
        () => !droppedRef.current && latestRef.current !== null && latestRef.current !== savedRef.current,
        [],
    );

    // Discard: the working copy is going away, nothing is written any more
    const drop = React.useCallback(() => {
        droppedRef.current = true;
        clearTimeout(timerRef.current);
    }, []);

    React.useEffect(() => {
        registerBuffer(file.path, { flush, hasPending, drop, reload: load });
        return () => registerBuffer(file.path, null);
    }, [file.path, flush, hasPending, drop, load, registerBuffer]);

    // The cursor on the line and column asked, once the text is there (again after a reload)
    React.useEffect(() => {
        if (!view || !jump) {
            return;
        }
        const doc = view.state.doc;
        const line = doc.line(Math.min(Math.max(jump.line ?? 1, 1), doc.lines));
        const position = Math.min(line.from + Math.max((jump.column ?? 1) - 1, 0), line.to);
        view.dispatch({ selection: { anchor: position }, effects: EditorView.scrollIntoView(position, { y: "center" }) });
        view.focus();
    }, [view, jump]);

    // Unmounted (tab closed, page left inside the site): what was typed in the last second is written
    const flushRef = React.useRef(flush);
    flushRef.current = flush;
    React.useEffect(() => () => {
        if (hasPending()) {
            flushRef.current().catch(() => {});
        }
    }, [hasPending]);

    const onChange = React.useCallback(value => {
        latestRef.current = value;
        if (statusRef.current !== "conflict") {
            changeStatus(value === savedRef.current ? "saved" : "pending");
        }
        clearTimeout(timerRef.current);
        timerRef.current = setTimeout(() => flush().catch(() => {}), AUTOSAVE_DELAY);
    }, [changeStatus, flush]);

    // "Overwrite": the ETag of the server's version, then this tab's text over it
    const overwrite = React.useCallback(() => {
        api.editor().readFile(bookId, file.path).then(res => {
            etagRef.current = etagOf(res.headers);
            savedRef.current = null;
            changeStatus("pending");
            return flush();
        }).catch(() => {});
    }, [api, bookId, file.path, changeStatus, flush]);

    if (error) {
        return <Alert type="error" showIcon title={`"${file.path}" could not be loaded`} description={error} style={{ margin: 16 }}/>;
    }
    if (!loaded) {
        return <Skeleton active paragraph={{ rows: 12 }} style={{ padding: 16 }}/>;
    }

    return <Flex vertical style={{ height: "100%" }}>
        {!loaded.utf8 && <Alert
            type="warning"
            showIcon
            banner
            title="This file is not UTF-8: it is shown read-only, since saving it would convert it."
        />}
        {status === "conflict" && <Alert
            type="error"
            showIcon
            banner
            title="This file was changed elsewhere (another tab?) since it was loaded here."
            action={<Space>
                <Button size="small" onClick={load}>Reload (drop my changes)</Button>
                <Button size="small" danger onClick={overwrite}>Overwrite</Button>
            </Space>}
        />}
        <div style={{ flex: 1, minHeight: 0 }}>
            <CodeEditor
                key={version}
                value={loaded.text}
                fileName={file.path}
                readOnly={!loaded.utf8}
                lineWrapping
                onChange={onChange}
                onSave={() => flush().catch(() => {})}
                onCreateEditor={setView}
                extensions={extensions}
            />
        </div>
    </Flex>;
}
