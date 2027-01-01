import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import BackupDrawer from "@BooksBundle/components/editor/BackupDrawer";
import BookBrowser, { baseName } from "@BooksBundle/components/editor/BookBrowser";
import BookPreviewDrawer from "@BooksBundle/components/editor/BookPreviewDrawer";
import EditorContext from "@BooksBundle/components/editor/EditorContext";
import { EDITOR_SPELLCHECK, useStoredFlag } from "@BooksBundle/components/editor/editorPrefs";
import { elementAt, startTagPosition } from "@BooksBundle/components/editor/elementIndex";
import EpubCheckPanel from "@BooksBundle/components/editor/EpubCheckPanel";
import FindReplacePanel from "@BooksBundle/components/editor/FindReplacePanel";
import MediaFileView from "@BooksBundle/components/editor/MediaFileView";
import MetadataDrawer from "@BooksBundle/components/editor/MetadataDrawer";
import PreviewPane, { isPreviewable } from "@BooksBundle/components/editor/PreviewPane";
import ProblemsPanel, { fetchProblems, NotWellFormedWarning } from "@BooksBundle/components/editor/ProblemsPanel";
import { importedStyleSheets, linkedStyleSheets, reformatKind, reformatText } from "@BooksBundle/components/editor/reformat";
import ReportsPanel from "@BooksBundle/components/editor/ReportsPanel";
import { isEnglish, readIgnoredWords, refreshSpellcheck, spellcheckExtension, writeIgnoredWords } from "@BooksBundle/components/editor/spellcheck";
import { SplitAtCursor } from "@BooksBundle/components/editor/SplitMerge";
import TextFileEditor from "@BooksBundle/components/editor/TextFileEditor";
import TocDrawer from "@BooksBundle/components/editor/TocDrawer";
import { isXhtmlPath, xmlLintExtensions } from "@BooksBundle/components/editor/xmlLint";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import "@BooksBundle/styles/editor.css";
import Hint from "@CoreBundle/components/Hint";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { useCurrentUser } from "@CoreBundle/components/user/CurrentUserContext";
import {
    AlignLeftOutlined,
    ArrowLeftOutlined,
    CheckCircleOutlined,
    CloseOutlined,
    BookOutlined,
    DeleteOutlined,
    DownOutlined,
    ExclamationCircleFilled,
    EyeInvisibleOutlined,
    EyeOutlined,
    FileSearchOutlined,
    FileTextOutlined,
    FolderOpenOutlined,
    HistoryOutlined,
    LoadingOutlined,
    MedicineBoxOutlined,
    SafetyCertificateOutlined,
    ScissorOutlined,
    SaveOutlined,
    SearchOutlined,
    TagsOutlined,
    ToolOutlined,
    UnorderedListOutlined,
} from "@ant-design/icons";
import { EditorView } from "@uiw/react-codemirror";
import { Alert, App, Badge, Button, Drawer, Dropdown, Empty, Flex, Grid, Layout, Result, Space, Spin, Splitter, Tabs, Tooltip, Typography, theme } from "antd";
import React from "react";
import { useNavigate, useParams } from "react-router";

const { Text } = Typography;
const { useBreakpoint } = Grid;

/** Pause after a cursor move before the preview follows it (README §6.7, Sync) */
const SYNC_DELAY = 250;

/** The smallest change from one text to another (common start and end left out), so the cursor stays where it was */
function minimalChange(from, to) {
    let start = 0;
    while (start < from.length && start < to.length && from[start] === to[start]) {
        start++;
    }
    let end = 0;
    while (end < from.length - start && end < to.length - start && from[from.length - 1 - end] === to[to.length - 1 - end]) {
        end++;
    }
    return { from: start, to: from.length - end, insert: to.slice(start, to.length - end) };
}

/**
 * The text of the Save confirmation: what will be written, the .bak, and the annotations that have no text anchor
 * (their CFI may move with the text; the reader cannot find them again)
 */
function saveSummary(state) {
    const withoutAnchor = state.without_anchor ?? {};
    const unanchored = (withoutAnchor.bookmarks ?? 0) + (withoutAnchor.notes ?? 0) + (withoutAnchor.positions ?? 0);
    return <Space orientation="vertical" size={8}>
        <span>{state.modified_count} changed file(s) are written into the book's .epub.</span>
        {!state.last_saved && <span>The book as it is now is kept next to it as <Text code>.bak</Text>.</span>}
        {unanchored > 0 && <Alert
            type="warning"
            showIcon
            title="Some reading positions may move"
            description={`${withoutAnchor.bookmarks ?? 0} bookmark(s), ${withoutAnchor.notes ?? 0} note(s) and ${withoutAnchor.positions ?? 0} reading position(s) of the readers were saved before text anchors existed: if text changes before them, they point elsewhere.`}
        />}
    </Space>;
}

/**
 * The EPUB editor of a book (…/books/:bookId/edit, books admins only; README §6.6), like Sigil:
 * - opening the page opens the editor on the server (the book is extracted into a working copy, or its session is
 *   taken up again);
 * - the Book Browser on the left, the open files in tabs (text in CodeMirror, written back into the working copy by
 *   itself; images and other files shown with their information);
 * - the preview of the last page shown on the right (README §6.7), reloaded after each write; the whole book with
 *   foliate in a drawer ("Book preview");
 * - Save rebuilds the .epub from the working copy (after the pending writes; with a confirmation, and a choice when
 *   the file changed on disk), Discard changes drops the working copy, Close leaves (the session stays when it has
 *   changes to save);
 * - the tools built on the editor (README §6.8) get what they need from EditorContext, open from the Tools menu,
 *   and show their results in the panel under the tabs (panels) or in a drawer of their own.
 */
export default function BookEdit() {
    const { bookId } = useParams();
    const api = useBackendApi();
    const { paths } = useLibrary();
    const navigate = useNavigate();
    const { message, modal } = App.useApp();
    const { loading: userLoading } = useCurrentUser();
    const isAdmin = useIsBooksAdmin();
    const screens = useBreakpoint();
    const isSmall = !screens.md;
    const { token } = theme.useToken();

    const [state, setState] = React.useState(null);
    const [error, setError] = React.useState(null);
    const [title, setTitle] = React.useState(null);
    // The book's language (dc:language), for the spell check (English only)
    const [language, setLanguage] = React.useState(null);
    const [tabs, setTabs] = React.useState([]);
    const [activePath, setActivePath] = React.useState(null);
    const [statuses, setStatuses] = React.useState({});
    const [busy, setBusy] = React.useState(null);
    const [browserOpen, setBrowserOpen] = React.useState(false);
    // The page in the preview: the last previewable file shown (a style sheet being edited keeps its page)
    const [previewPath, setPreviewPath] = React.useState(null);
    // Shown from the start on large screens; on phones it would cover the editor, the Preview button opens it
    const [previewVisible, setPreviewVisible] = React.useState(() => window.matchMedia("(min-width: 768px)").matches);
    const [reloadToken, setReloadToken] = React.useState(0);
    const [bookPreviewOpen, setBookPreviewOpen] = React.useState(false);
    const [toolsOpen, setToolsOpen] = React.useState(false);
    // Where the cursor goes in a tab (openAt): {path, line, column, nonce}
    const [jump, setJump] = React.useState(null);
    // The key of the panel shown under the tabs (see panels), null when none
    const [panel, setPanel] = React.useState(null);
    // What the problems panel is asked to do (ProblemsPanel, README §6.9): {action: "check"|"show"|"mend", result?, paths?}
    const [problemsRequest, setProblemsRequest] = React.useState(null);
    // The drawers of the metadata and table of contents tools (README §6.12)
    const [metadataOpen, setMetadataOpen] = React.useState(false);
    const [tocOpen, setTocOpen] = React.useState(false);
    // The drawer of the .bak (README §6.17)
    const [backupOpen, setBackupOpen] = React.useState(false);
    // "Split at cursor…" of the Tools menu (README §6.18): {path, line, column, nonce}, the dialog opens at each new one
    const [splitRequest, setSplitRequest] = React.useState(null);
    // After a split or a merge, the notification's button opens the table of contents (README §6.18)
    const suggestToc = React.useCallback(() => setTocOpen(true), []);
    // "Run EPUBCheck" of the Tools menu: the EPUBCheck panel starts a run while it is not 0, then puts it back
    const [epubCheckRequest, setEpubCheckRequest] = React.useState(0);
    const epubCheckRequestHandled = React.useCallback(() => setEpubCheckRequest(0), []);
    // "Reports…" of the Tools menu (README §6.16): a new value checks the book again, also while the panel is open
    const [reportsRequest, setReportsRequest] = React.useState(0);
    // path => {flush, hasPending, drop, reload} of every open text file
    const buffersRef = React.useRef(new Map());
    const refreshTimer = React.useRef(null);
    // path => the CodeMirror view of every open text file (getView of EditorContext: the cursor)
    const viewsRef = React.useRef(new Map());
    // The element at the cursor of the previewed page, for the preview's Sync: {path, index, name, nonce}
    const [syncTarget, setSyncTarget] = React.useState(null);
    const syncTimer = React.useRef(null);
    const lastSyncRef = React.useRef(null);
    // An element clicked in the preview whose tab has no view yet: the cursor goes there once it has one
    const pendingRevealRef = React.useRef(null);
    // The CodeMirror extensions of each open file, made once per path (a new array would reconfigure the editor)
    const extensionsRef = React.useRef(new Map());
    // Spell check (README §6.15): the switch (remembered by the browser), on only for an English book; the words
    // ignored in this book. The editors read both through refs at each check
    const [spellcheck, setSpellcheck] = useStoredFlag(EDITOR_SPELLCHECK, false);
    const spellcheckOn = spellcheck && isEnglish(language);
    const spellcheckOnRef = React.useRef(spellcheckOn);
    spellcheckOnRef.current = spellcheckOn;
    const ignoredWordsRef = React.useRef(null);
    if (ignoredWordsRef.current === null) {
        ignoredWordsRef.current = readIgnoredWords(bookId);
    }

    const filesByPath = React.useMemo(() => new Map((state?.files ?? []).map(file => [file.path, file])), [state]);

    // Back where the editor was opened from, or to the library when it was opened directly. The index react-router
    // keeps in the history tells, also after a redirect from an old address, which gives the location a new key
    const leave = React.useCallback(() => {
        if (window.history.state?.idx > 0) {
            navigate(-1);
        } else {
            navigate(paths.all);
        }
    }, [navigate, paths]);

    const openFile = React.useCallback(file => {
        setTabs(current => current.some(tab => tab.path === file.path) ? current : [...current, { path: file.path }]);
        setActivePath(file.path);
        setBrowserOpen(false);
    }, []);

    // Open the editor on the server, then the first text file of the spine
    React.useEffect(() => {
        if (!isAdmin) {
            return;
        }
        let active = true;
        api.editor().open(bookId).then(res => {
            if (!active) {
                return;
            }
            setState(res.data);
            const first = res.data.files.find(file => file.group === "text" && file.spine_index !== null) ?? res.data.files.find(file => file.text);
            if (first) {
                openFile(first);
            }
        }, err => {
            if (active) {
                setError(err.response?.data?.detail ?? err.message);
            }
        });
        api.books().getMetadata(bookId).then(res => {
            if (active) {
                setTitle(res.data.book_metadata?.title ?? null);
                setLanguage(res.data.book_metadata?.language ?? null);
            }
        }, () => {});
        return () => {
            active = false;
        };
    }, [api, bookId, isAdmin, openFile]);

    React.useEffect(() => {
        if (isPreviewable(filesByPath.get(activePath))) {
            setPreviewPath(activePath);
        }
    }, [activePath, filesByPath]);

    // Sync, editor → preview (README §6.7): a while after the cursor stops in the previewed page, the element there
    // (its position among the start tags) goes to the preview, which scrolls to it. Only when it is another element
    const previewPathRef = React.useRef(previewPath);
    previewPathRef.current = previewPath;
    const onCursor = React.useCallback((path, view) => {
        if (path !== previewPathRef.current) {
            return;
        }
        clearTimeout(syncTimer.current);
        syncTimer.current = setTimeout(() => {
            if (path !== previewPathRef.current) {
                return;
            }
            const target = elementAt(view.state, view.state.selection.main.head);
            const last = lastSyncRef.current;
            if (!target || (last && last.path === path && last.index === target.index && last.name === target.name)) {
                return;
            }
            lastSyncRef.current = { path, ...target };
            setSyncTarget({ path, ...target, nonce: Date.now() });
        }, SYNC_DELAY);
    }, []);
    const onCursorRef = React.useRef(onCursor);
    onCursorRef.current = onCursor;
    React.useEffect(() => () => clearTimeout(syncTimer.current), []);

    // Asks every open editor to check its spelling again (switched, a word ignored)
    const refreshSpelling = React.useCallback(() => {
        viewsRef.current.forEach(view => view.dispatch({ effects: refreshSpellcheck.of(null) }));
    }, []);
    const ignoreWord = React.useCallback(word => {
        ignoredWordsRef.current = new Set([...ignoredWordsRef.current, word]);
        writeIgnoredWords(bookId, ignoredWordsRef.current);
        refreshSpelling();
    }, [bookId, refreshSpelling]);
    const ignoreWordRef = React.useRef(ignoreWord);
    ignoreWordRef.current = ignoreWord;
    React.useEffect(() => {
        refreshSpelling();
    }, [spellcheckOn, refreshSpelling]);

    // The extensions of a file's editor: its lint (README §6.9), the cursor listener of the Sync, and the spell check
    // of the pages
    const extensionsFor = React.useCallback(path => {
        if (!extensionsRef.current.has(path)) {
            extensionsRef.current.set(path, [
                ...(xmlLintExtensions(path) ?? []),
                EditorView.updateListener.of(update => {
                    if (update.selectionSet || update.docChanged) {
                        onCursorRef.current(path, update.view);
                    }
                }),
                ...(reformatKind(path) === "html" ? spellcheckExtension({
                    enabled: () => spellcheckOnRef.current,
                    ignored: () => ignoredWordsRef.current,
                    ignore: word => ignoreWordRef.current(word),
                }) : []),
            ]);
        }
        return extensionsRef.current.get(path);
    }, []);

    const openAt = React.useCallback((path, position = {}) => {
        const file = filesByPath.get(path);
        if (!file) {
            message.warning(`The book has no file "${path}".`);
            return;
        }
        openFile(file);
        if (file.text) {
            setJump({ path, line: position.line ?? 1, column: position.column ?? 1, nonce: Date.now() });
        }
    }, [filesByPath, openFile, message]);

    const refreshState = React.useCallback(() => {
        clearTimeout(refreshTimer.current);
        refreshTimer.current = setTimeout(() => {
            api.editor().state(bookId).then(res => setState(res.data), () => {});
        }, 400);
    }, [api, bookId]);

    React.useEffect(() => () => clearTimeout(refreshTimer.current), []);

    // Sync, preview → editor: the cursor goes to the start tag of the element clicked in the preview, in its tab
    const revealInEditor = React.useCallback((view, { index, name }) => {
        const position = startTagPosition(view.state, index, name);
        if (position === null) {
            return;
        }
        view.dispatch({ selection: { anchor: position }, effects: EditorView.scrollIntoView(position, { y: "center" }) });
        view.focus();
    }, []);

    const registerView = React.useCallback((path, view) => {
        if (view) {
            viewsRef.current.set(path, view);
            const pending = pendingRevealRef.current;
            if (pending?.path === path) {
                pendingRevealRef.current = null;
                revealInEditor(view, pending);
            }
        } else {
            viewsRef.current.delete(path);
        }
    }, [revealInEditor]);

    const registerBuffer = React.useCallback((path, buffer) => {
        if (buffer) {
            buffersRef.current.set(path, buffer);
        } else {
            buffersRef.current.delete(path);
        }
    }, []);

    // After a write: the preview reloads, the changed files of the state are read again
    const onWritten = React.useCallback(() => {
        setReloadToken(token => token + 1);
        refreshState();
    }, [refreshState]);

    const onStatus = React.useCallback((path, status) => {
        setStatuses(current => current[path] === status ? current : { ...current, [path]: status });
    }, []);

    // Writes every pending buffer into the working copy; rejects when one cannot be written
    const flushAll = React.useCallback(
        () => Promise.all([...buffersRef.current.values()].map(buffer => buffer.flush())),
        [],
    );

    // A change made on the server over several files (Mend, Replace all, a rename...): the tabs are written first,
    // so the server works on what the user sees; then the tabs of the files renamed or moved follow them, those of
    // the files deleted close without writing anything, the tabs of the changed files take the new text, and the
    // state and the preview are refreshed. Resolves to the answer's data ({result, changed, renamed, deleted, state}).
    // When the request fails, the server may have written some files before it stopped (a disk error halfway through
    // Mend), and an error does not say which: the tabs with nothing pending take the server's text again, those typed
    // in meanwhile are written now (with their ETag, so a file the server changed shows the conflict banner), and the
    // state and the preview are refreshed. Rejects as the request did. A failing flushAll() sent nothing
    const runChange = React.useCallback(request => flushAll().then(() => request().catch(err => {
        buffersRef.current.forEach(buffer => buffer.hasPending() ? buffer.flush().catch(() => {}) : buffer.reload());
        refreshState();
        setReloadToken(token => token + 1);
        throw err;
    })).then(res => {
        const data = res.data;
        const deleted = new Set(data.deleted ?? []);
        const renamed = new Map((data.renamed ?? []).map(({ from, to }) => [from, to]));
        if (deleted.size > 0 || renamed.size > 0) {
            // Their files are gone from those paths: nothing more is written there (a renamed tab opens again)
            [...deleted, ...renamed.keys()].forEach(path => buffersRef.current.get(path)?.drop());
            const follow = path => renamed.get(path) ?? path;
            setTabs(current => current.filter(tab => !deleted.has(tab.path)).map(tab => ({ ...tab, path: follow(tab.path) })));
            setActivePath(current => current === null ? null : follow(current));
            setStatuses(current => Object.fromEntries(Object.entries(current).filter(([path]) => !deleted.has(path) && !renamed.has(path))));
            setPreviewPath(current => current === null || deleted.has(current) ? null : follow(current));
            // A jump belongs to the tab it was made for: a renamed tab opens again at the top
            setJump(current => current && (deleted.has(current.path) || renamed.has(current.path)) ? null : current);
        }
        (data.changed ?? []).forEach(({ path }) => buffersRef.current.get(path)?.reload());
        if (data.state) {
            setState(data.state);
        }
        setReloadToken(token => token + 1);
        return data;
    }), [flushAll, refreshState]);

    const closePanel = React.useCallback(() => setPanel(null), []);

    const getView = React.useCallback(path => viewsRef.current.get(path) ?? null, []);

    // A click in the preview (Sync on): its page's tab is shown, and the cursor goes to the element. A tab that is
    // not open yet (or still loading) gets it once its editor exists
    const onPreviewElementClick = React.useCallback((path, index, name) => {
        const file = filesByPath.get(path);
        if (!file) {
            return;
        }
        openFile(file);
        const view = viewsRef.current.get(path);
        if (view) {
            // After the tab is shown: CodeMirror cannot scroll while its tab is hidden
            setTimeout(() => revealInEditor(view, { index, name }), 0);
        } else {
            pendingRevealRef.current = { path, index, name };
        }
    }, [filesByPath, openFile, revealInEditor]);

    // Reformat (README §6.14): the text of the tab shown, reformatted and checked in the browser, then put into its
    // buffer as one edit: the autosave writes it, Ctrl+Z undoes it
    const activePathRef = React.useRef(activePath);
    activePathRef.current = activePath;
    const filesByPathRef = React.useRef(filesByPath);
    filesByPathRef.current = filesByPath;
    // The text of a style sheet of the book: its tab's buffer when it is open, else the working copy's file. One that
    // cannot be read refuses the reformat: its white-space rules would not be checked
    const readCssText = React.useCallback(path => {
        const view = viewsRef.current.get(path);
        if (view) {
            return Promise.resolve(view.state.doc.toString());
        }
        return api.editor().readFile(bookId, path).then(
            res => new TextDecoder("utf-8").decode(res.data),
            () => Promise.reject(new Error(`The style sheet ${path} could not be read: the page is left as it is.`)),
        );
    }, [api, bookId]);
    const reformat = React.useCallback(() => {
        const path = activePathRef.current;
        const view = viewsRef.current.get(path);
        if (!view || !reformatKind(path)) {
            return;
        }
        if (view.state.readOnly) {
            message.warning("This file is read-only (not UTF-8): it cannot be reformatted.");
            return;
        }
        const text = view.state.doc.toString();
        const hide = message.loading("Reformatting…", 0);
        // The style sheets the page links to, and those they or its <style> blocks @import, found as the server finds
        // a file (exact, then another letter case): a file the book does not have has no rules
        const cssTexts = async doc => {
            const files = filesByPathRef.current;
            const lower = new Map([...files.keys()].map(key => [key.normalize("NFC").toLowerCase(), key]));
            const find = css => files.has(css) ? css : lower.get(css.normalize("NFC").toLowerCase());
            const texts = [];
            const seen = new Set();
            let next = [
                ...linkedStyleSheets(doc, path),
                ...Array.from(doc.getElementsByTagName("style"), style => importedStyleSheets(style.textContent, path)).flat(),
            ];
            while (next.length > 0) {
                const paths = next.map(find).filter(css => css && !seen.has(css));
                paths.forEach(css => seen.add(css));
                const read = await Promise.all(paths.map(readCssText));
                texts.push(...read);
                next = read.flatMap((css, index) => importedStyleSheets(css, paths[index]));
            }
            return texts;
        };
        reformatText(text, path, { cssTexts }).then(result => {
            if (viewsRef.current.get(path) !== view) {
                message.warning("The tab was reloaded while it was being reformatted: try again.");
            } else if (view.state.doc.toString() !== text) {
                message.warning("The file changed while it was being reformatted: try again.");
            } else if (result === text) {
                message.info("Already formatted: nothing to change.");
            } else {
                view.dispatch({ changes: minimalChange(text, result), userEvent: "input.reformat" });
                message.success("Reformatted (Ctrl+Z undoes it).");
            }
        }, err => message.error(err.message ?? "The file could not be reformatted.", 6)).finally(hide);
    }, [message, readCssText]);

    // Opens the problems panel with something to do (a new object each time, so the same request runs again). The
    // pending tabs are written first: opening the panel on a large screen moves the tabs in the layout, which mounts
    // them again (and reloads them from the working copy)
    const requestProblems = React.useCallback(request => {
        flushAll().catch(() => {}).finally(() => {
            setProblemsRequest({ ...request });
            setPanel("problems");
        });
    }, [flushAll]);

    const editorContext = React.useMemo(() => ({
        bookId,
        state,
        filesByPath,
        activePath,
        getView,
        flushAll,
        runChange,
        refreshState,
        openAt,
        openPanel: setPanel,
        closePanel,
    }), [bookId, state, filesByPath, activePath, getView, flushAll, runChange, refreshState, openAt, closePanel]);

    // The browser asks before leaving the page while a buffer is not written yet. When the page is left anyway, or
    // with nothing pending, the server is told: it removes the session if nothing is left to save (§6.4)
    React.useEffect(() => {
        const onBeforeUnload = event => {
            if ([...buffersRef.current.values()].some(buffer => buffer.hasPending())) {
                event.preventDefault();
            }
        };
        const onPageHide = () => navigator.sendBeacon?.(api.editor().closeUrl(bookId));
        window.addEventListener("beforeunload", onBeforeUnload);
        window.addEventListener("pagehide", onPageHide);
        return () => {
            window.removeEventListener("beforeunload", onBeforeUnload);
            window.removeEventListener("pagehide", onPageHide);
        };
    }, [api, bookId]);

    // Ctrl+Shift+F opens Find and replace (README §6.11), as in Sigil and most code editors; Shift+Alt+F reformats
    // the file shown (README §6.14), as in VS Code
    const reformatRef = React.useRef(reformat);
    reformatRef.current = reformat;
    React.useEffect(() => {
        const onKeyDown = event => {
            if ((event.ctrlKey || event.metaKey) && event.shiftKey && event.key.toLowerCase() === "f") {
                event.preventDefault();
                setPanel("search");
            } else if (event.shiftKey && event.altKey && !event.ctrlKey && !event.metaKey && event.code === "KeyF") {
                event.preventDefault();
                reformatRef.current();
            }
        };
        window.addEventListener("keydown", onKeyDown);
        return () => window.removeEventListener("keydown", onKeyDown);
    }, []);

    // Left inside the site (browser Back, a link): the pending buffers are written, then the same "close"
    React.useEffect(() => () => {
        flushAll().catch(() => {}).finally(() => api.editor().close(bookId).catch(() => {}));
    }, [api, bookId, flushAll]);

    const runSave = React.useCallback(overwrite => {
        setBusy("save");
        return api.editor().save(bookId, overwrite).then(res => {
            setState(res.data.state);
            if (res.data.saved) {
                message.success("Saved into the .epub");
                res.data.warnings.forEach(warning => message.warning(warning, 8));
            } else {
                res.data.warnings.forEach(warning => message.info(warning));
            }
        }, err => {
            if (err.response?.status === 409 && err.response.data?.reason === "source_changed") {
                modal.confirm({
                    icon: <ExclamationCircleFilled/>,
                    title: "The .epub changed on disk",
                    content: "The book's file was changed (or replaced) since it was opened in the editor. Saving now replaces it with the editor's version, and keeps the file on disk as .bak; to start again from the new file, use Discard changes instead.",
                    okText: "Overwrite the file",
                    okButtonProps: { danger: true },
                    onOk: () => runSave(true),
                });
                return;
            }
            message.error(err.response?.data?.detail ?? "The book could not be saved.");
        }).finally(() => setBusy(null));
    }, [api, bookId, message, modal]);

    const save = React.useCallback(() => {
        // Busy from the first click: the pending writes, the confirmation, then the Save
        setBusy("save");
        flushAll().then(() => Promise.all([
            api.editor().state(bookId),
            // Files that are not well-formed are saved too, as Sigil does, after a warning (README §6.9). A check that
            // fails warns of nothing: it never stops a Save
            fetchProblems(api, bookId).catch(() => null),
        ])).then(([res, problems]) => {
            setState(res.data);
            const notWellFormed = problems?.not_well_formed ?? [];
            const confirmation = modal.confirm({
                icon: <SaveOutlined/>,
                title: "Save into the .epub?",
                content: <Space orientation="vertical" size={8}>
                    {saveSummary(res.data)}
                    {notWellFormed.length > 0 && <NotWellFormedWarning files={notWellFormed}/>}
                </Space>,
                okText: notWellFormed.length > 0 ? "Save anyway" : "Save",
                onOk: () => runSave(false),
                onCancel: () => setBusy(null),
                footer: notWellFormed.length > 0 ? (_, { OkBtn, CancelBtn }) => <>
                    <Button onClick={() => {
                        confirmation.destroy();
                        setBusy(null);
                        requestProblems({ action: "show", result: problems });
                    }}>
                        Show the problems
                    </Button>
                    <CancelBtn/>
                    <OkBtn/>
                </> : undefined,
            });
        }, err => {
            setBusy(null);
            message.error(err.response?.data?.detail ?? err.message ?? "A file could not be written: nothing was saved.");
        });
    }, [api, bookId, flushAll, modal, runSave, message, requestProblems]);

    const discard = React.useCallback(() => {
        modal.confirm({
            icon: <ExclamationCircleFilled/>,
            title: "Discard every change?",
            content: "The working copy is removed: the changes not saved into the .epub are lost. The .epub (and its .bak, if any) stay as they are.",
            okText: "Discard changes",
            okButtonProps: { danger: true },
            onOk: () => {
                // Nothing is written any more: the working copy is going away
                buffersRef.current.forEach(buffer => buffer.drop());
                return api.withErrorHandling().editor().discard(bookId).then(() => {
                    message.success("Changes discarded");
                    leave();
                });
            },
        });
    }, [api, bookId, modal, message, leave]);

    const close = React.useCallback(() => {
        setBusy("close");
        flushAll()
            .then(() => api.editor().close(bookId))
            .then(res => {
                if (!res.data.closed) {
                    message.info("The changes not saved into the .epub are kept: the book shows \"unsaved changes\" until they are saved or discarded.", 6);
                }
                leave();
            }, err => message.error(err.response?.data?.detail ?? err.message ?? "A file could not be written."))
            .finally(() => setBusy(null));
    }, [api, bookId, flushAll, message, leave]);

    // The shown tab is always one of the open ones: the last one when the shown one was closed
    React.useEffect(() => {
        if (!tabs.some(tab => tab.path === activePath)) {
            setActivePath(tabs.at(-1)?.path ?? null);
        }
    }, [tabs, activePath]);

    const closeTab = React.useCallback(path => {
        const buffer = buffersRef.current.get(path);
        const remove = () => setTabs(current => current.filter(tab => tab.path !== path));
        if (buffer) {
            buffer.flush().then(remove, err => message.error(err.response?.data?.detail ?? err.message));
        } else {
            remove();
        }
    }, [message]);

    if (userLoading) {
        return <Spin fullscreen/>;
    }
    if (!isAdmin) {
        return <Result status="403" title="Books admins only" subTitle="The EPUB editor changes the files of the library." extra={<Button onClick={leave}>Back</Button>}/>;
    }
    if (error) {
        return <Result status="error" title="The book cannot be opened in the editor" subTitle={error} extra={<Button onClick={leave}>Back</Button>}/>;
    }
    if (!state) {
        return <Spin fullscreen description="Opening the book…"/>;
    }

    // The tools of the editor (README §6.8), in the Tools menu: {key, label, icon, onClick}
    const tools = [
        // Well-formedness and Mend (README §6.9)
        { key: "well-formedness", label: "Check well-formedness", icon: <CheckCircleOutlined/>, onClick: () => requestProblems({ action: "check" }) },
        ...(isXhtmlPath(activePath) ? [{
            key: "mend-file",
            label: `Mend ${baseName(activePath)}…`,
            icon: <MedicineBoxOutlined/>,
            onClick: () => requestProblems({ action: "mend", paths: [activePath] }),
        }] : []),
        // Split at cursor (README §6.18)
        ...(isXhtmlPath(activePath) ? [{
            key: "split",
            label: `Split ${baseName(activePath)} at cursor…`,
            icon: <ScissorOutlined/>,
            onClick: () => {
                const view = getView(activePath);
                if (!view) {
                    return;
                }
                const head = view.state.selection.main.head;
                const line = view.state.doc.lineAt(head);
                setSplitRequest({ path: activePath, line: line.number, column: head - line.from + 1, nonce: Date.now() });
            },
        }] : []),
        // Find and replace (README §6.11)
        { key: "search", label: "Find and replace (Ctrl+Shift+F)", icon: <SearchOutlined/>, onClick: () => setPanel("search") },
        // Reformat (README §6.14)
        ...(reformatKind(activePath) && filesByPath.get(activePath)?.text ? [{
            key: "reformat",
            label: `Reformat ${baseName(activePath)} (Shift+Alt+F)`,
            icon: <AlignLeftOutlined/>,
            onClick: reformat,
        }] : []),
        // Spell check (README §6.15)
        {
            key: "spellcheck",
            label: isEnglish(language)
                ? `Spell check: ${spellcheck ? "on" : "off"} (English)`
                : "Spell check (English books only)",
            icon: <FileTextOutlined/>,
            disabled: !isEnglish(language),
            onClick: () => setSpellcheck(!spellcheck),
        },
        // Reports (README §6.16)
        {
            key: "reports",
            label: "Reports…",
            icon: <FileSearchOutlined/>,
            onClick: () => {
                setReportsRequest(Date.now());
                setPanel("reports");
            },
        },
        // Metadata and table of contents (README §6.12)
        { key: "metadata", label: "Metadata…", icon: <TagsOutlined/>, onClick: () => setMetadataOpen(true) },
        { key: "toc", label: "Table of contents…", icon: <UnorderedListOutlined/>, onClick: () => setTocOpen(true) },
        // The .bak: compare and restore (README §6.17)
        { key: "backup", label: "Compare with backup (.bak)…", icon: <HistoryOutlined/>, onClick: () => setBackupOpen(true) },
        // EPUBCheck (README §6.13)
        {
            key: "epubcheck",
            label: "Run EPUBCheck",
            icon: <SafetyCertificateOutlined/>,
            onClick: () => {
                setEpubCheckRequest(Date.now());
                setPanel("epubcheck");
            },
        },
    ];
    // The panels under the tabs, by key (openPanel): {title, content}
    const panels = {
        problems: { title: "Problems", content: <ProblemsPanel request={problemsRequest}/> },
        search: { title: "Find and replace", content: <FindReplacePanel currentPath={activePath}/> },
        // Reports (README §6.16)
        reports: { title: "Reports", content: <ReportsPanel request={reportsRequest}/> },
        // EPUBCheck (README §6.13)
        epubcheck: {
            title: "EPUBCheck",
            content: <EpubCheckPanel runRequest={epubCheckRequest} onRunRequestHandled={epubCheckRequestHandled}/>,
        },
    };
    const shownPanel = panel ? panels[panel] ?? null : null;

    const pendingCount = Object.values(statuses).filter(status => status === "pending" || status === "saving").length;
    const browser = <BookBrowser files={state.files} selected={activePath} onOpen={openFile} onSuggestToc={suggestToc}/>;
    const preview = <PreviewPane
        bookId={bookId}
        file={filesByPath.get(previewPath) ?? null}
        reloadToken={reloadToken}
        syncTarget={syncTarget}
        onElementClick={onPreviewElementClick}
    />;

    const tabItems = tabs.map(tab => {
        const file = filesByPath.get(tab.path) ?? { path: tab.path, media_type: "application/octet-stream", text: false };
        const status = statuses[tab.path];
        return {
            key: tab.path,
            label: <Tooltip title={tab.path} mouseEnterDelay={0.6}>
                <Space size={4}>
                    {baseName(tab.path)}
                    {(status === "pending" || status === "saving") && <LoadingOutlined style={{ fontSize: 10 }}/>}
                    {status === "conflict" || status === "error"
                        ? <Badge status="error"/>
                        : file.modified && <Badge color={token.colorWarning}/>}
                </Space>
            </Tooltip>,
            children: file.text
                ? <TextFileEditor
                    bookId={bookId}
                    file={file}
                    registerBuffer={registerBuffer}
                    onStatus={onStatus}
                    onWritten={onWritten}
                    jump={jump?.path === tab.path ? jump : null}
                    extensions={extensionsFor(tab.path)}
                    onView={registerView}
                />
                : <MediaFileView bookId={bookId} file={file}/>,
        };
    });

    const editorTabs = <EditorTabs items={tabItems} activePath={activePath} setActivePath={setActivePath} closeTab={closeTab}/>;
    const panelView = shownPanel && <EditorPanel title={shownPanel.title} onClose={closePanel}>{shownPanel.content}</EditorPanel>;

    return <EditorContext.Provider value={editorContext}><Layout className="viewport-height">
        <Layout.Header style={{
            height: "auto",
            padding: isSmall ? 8 : "8px 12px",
            lineHeight: "normal",
            background: token.colorBgContainer,
            borderBottom: `${token.lineWidth}px ${token.lineType} ${token.colorSplit}`,
        }}>
            <Flex gap={8} align="center" wrap>
                <Tooltip title="Close the editor"><Button icon={<ArrowLeftOutlined/>} onClick={close} loading={busy === "close"} aria-label="Close"/></Tooltip>
                {/* On a small screen the buttons keep their icon only, and the arrow is the only Close: with the labels they took
                    three rows */}
                {isSmall && <Hint title="Files"><Button icon={<FolderOpenOutlined/>} onClick={() => setBrowserOpen(true)} aria-label="Files"/></Hint>}
                <Flex vertical style={{ flex: 1, minWidth: 120 }}>
                    <Text strong ellipsis>{title ?? "Edit EPUB"}</Text>
                    <Text type="secondary" style={{ fontSize: token.fontSizeSM }} ellipsis>
                        {state.modified_count > 0 ? `${state.modified_count} changed file(s) not saved into the .epub` : "No changes to save"}
                        {pendingCount > 0 && " · writing…"}
                        {state.last_saved && ` · last saved ${new Date(state.last_saved).toLocaleString()}`}
                    </Text>
                </Flex>
                <Space wrap>
                    <Tooltip title={previewVisible ? "Hide the preview" : "Show the preview"}>
                        <Button
                            icon={previewVisible ? <EyeInvisibleOutlined/> : <EyeOutlined/>}
                            onClick={() => setPreviewVisible(visible => !visible)}
                            aria-label="Preview"
                        >
                            {!isSmall && "Preview"}
                        </Button>
                    </Tooltip>
                    <Hint title={isSmall ? "Book preview" : null}>
                        <Button
                            icon={<BookOutlined/>}
                            onClick={() => flushAll().catch(() => {}).finally(() => setBookPreviewOpen(true))}
                            aria-label="Book preview"
                        >
                            {!isSmall && "Book preview"}
                        </Button>
                    </Hint>
                    {tools.length > 0 && <Hint title={isSmall && !toolsOpen ? "Tools" : null}><Dropdown
                        trigger={["click"]}
                        onOpenChange={setToolsOpen}
                        menu={{ items: tools.map(({ key, label, icon, disabled }) => ({ key, label, icon, disabled })), onClick: ({ key }) => tools.find(tool => tool.key === key)?.onClick() }}
                    >
                        <Button icon={<ToolOutlined/>} aria-label="Tools">
                            {!isSmall && <>Tools <DownOutlined/></>}
                        </Button>
                    </Dropdown></Hint>}
                    <Button
                        type="primary"
                        icon={<SaveOutlined/>}
                        onClick={save}
                        loading={busy === "save"}
                        // Nothing changed, nothing being written, the file as it was: nothing to save
                        disabled={busy !== null || (state.modified_count === 0 && pendingCount === 0 && !state.source_changed)}
                    >
                        Save
                    </Button>
                    <Hint title={isSmall ? "Discard changes" : null}>
                        <Button
                            danger
                            icon={<DeleteOutlined/>}
                            onClick={discard}
                            disabled={busy !== null}
                            aria-label="Discard changes"
                        >
                            {!isSmall && "Discard changes"}
                        </Button>
                    </Hint>
                    {!isSmall && <Button icon={<CloseOutlined/>} onClick={close} disabled={busy !== null}>Close</Button>}
                </Space>
            </Flex>
        </Layout.Header>
        {state.source_changed && <Alert
            type="warning"
            showIcon
            banner
            title="The .epub changed on disk since it was opened here: a Save will ask before replacing it."
        />}
        {state.package_error && <Alert
            type="error"
            showIcon
            banner
            title={`The package document does not parse: the book cannot be saved until it is fixed. ${state.package_error}`}
        />}
        <Layout.Content style={{ flex: 1, minHeight: 0, background: token.colorBgContainer }}>
            {isSmall
                ? editorTabs
                : <Splitter style={{ height: "100%" }}>
                    <Splitter.Panel defaultSize={280} min={180} max="40%" collapsible style={{ overflow: "auto" }}>
                        {browser}
                    </Splitter.Panel>
                    <Splitter.Panel min={300} style={{ minWidth: 0 }}>
                        {/* Always the same splitter, the panel added or removed after the tabs: opening or closing it
                            must not remount the tabs (their editors would lose their cursor and undo history, and
                            reload while a write may still be on its way) */}
                        <Splitter orientation="vertical" style={{ height: "100%" }}>
                            <Splitter.Panel min={120}>{editorTabs}</Splitter.Panel>
                            {panelView && <Splitter.Panel defaultSize="35%" min={80} style={{ minHeight: 0 }}>{panelView}</Splitter.Panel>}
                        </Splitter>
                    </Splitter.Panel>
                    {previewVisible && <Splitter.Panel defaultSize="38%" min={240} style={{ minWidth: 0 }}>
                        {preview}
                    </Splitter.Panel>}
                </Splitter>}
        </Layout.Content>
        <Drawer open={browserOpen} onClose={() => setBrowserOpen(false)} placement="left" title="Files" size="85%">
            {browser}
        </Drawer>
        {/* On phones the preview is a drawer of its own, opened by the Preview button */}
        <Drawer
            open={isSmall && previewVisible && previewPath !== null && !browserOpen}
            onClose={() => setPreviewVisible(false)}
            placement="bottom"
            size="60%"
            mask={false}
            title={null}
            closable={false}
            styles={{ body: { padding: 0 } }}
        >
            {preview}
        </Drawer>
        {/* On phones the panel under the tabs is a drawer from the bottom */}
        <Drawer
            open={isSmall && shownPanel !== null}
            onClose={closePanel}
            placement="bottom"
            size="50%"
            title={shownPanel?.title}
            styles={{ body: { padding: 0 } }}
        >
            {shownPanel?.content}
        </Drawer>
        <BookPreviewDrawer
            open={bookPreviewOpen}
            onClose={() => setBookPreviewOpen(false)}
            bookId={bookId}
            files={state.files}
            startPath={previewPath}
        />
        <MetadataDrawer open={metadataOpen} onClose={() => setMetadataOpen(false)} onSaved={metadata => {
            setTitle(metadata.title);
            setLanguage(metadata.languages?.[0]?.value ?? null);
        }}/>
        <TocDrawer open={tocOpen} onClose={() => setTocOpen(false)}/>
        <BackupDrawer open={backupOpen} onClose={() => setBackupOpen(false)}/>
        <SplitAtCursor request={splitRequest} onSuggestToc={suggestToc}/>
    </Layout></EditorContext.Provider>;
}

/**
 * The panel under the tabs (large screens): a title bar with a close button, and the tool's content, which scrolls
 */
function EditorPanel({ title, onClose, children }) {
    const { token } = theme.useToken();
    return <Flex vertical style={{ height: "100%" }}>
        <Flex
            align="center"
            justify="space-between"
            style={{ padding: "2px 8px", borderBottom: `${token.lineWidth}px ${token.lineType} ${token.colorSplit}` }}
        >
            <Text strong>{title}</Text>
            <Button type="text" size="small" icon={<CloseOutlined/>} onClick={onClose} aria-label="Close the panel"/>
        </Flex>
        <div style={{ flex: 1, minHeight: 0, overflow: "auto" }}>{children}</div>
    </Flex>;
}

/**
 * The open files, one closable tab each (a closed tab writes its buffer first)
 */
function EditorTabs({ items, activePath, setActivePath, closeTab }) {
    if (items.length === 0) {
        return <Flex justify="center" align="center" style={{ height: "100%" }}>
            <Empty description="Open a file from the list"/>
        </Flex>;
    }
    return <Tabs
        className="book-editor-tabs"
        type="editable-card"
        hideAdd
        size="small"
        activeKey={activePath ?? undefined}
        onChange={setActivePath}
        onEdit={(key, action) => action === "remove" && closeTab(key)}
        items={items}
    />;
}
