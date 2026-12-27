import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { baseName } from "@BooksBundle/components/editor/BookBrowser";
import { useEditor } from "@BooksBundle/components/editor/EditorContext";
import { DeleteOutlined, ExclamationCircleFilled, SaveOutlined, SearchOutlined, SwapOutlined, WarningFilled } from "@ant-design/icons";
import { Alert, App, Button, Checkbox, Empty, Flex, Input, Modal, Popover, Segmented, Select, Table, Tooltip, Typography, theme } from "antd";
import React from "react";

const { Text } = Typography;

const DEFAULTS = {
    find: "",
    replace: "",
    regex: false,
    scope: "html",
    caseSensitive: false,
    wholeWords: false,
    dotAll: false,
    minimal: false,
};

/**
 * The form of each book while the panel is closed (closing it unmounts it): opening it again shows the last search
 * typed. The results are not kept: the files may have changed meanwhile.
 */
const remembered = new Map();

/** The saved searches (README §6.11): per browser, private to it, the same list for every book */
const SAVED_SEARCHES_KEY = "books.editor.savedSearches";
const SCOPES = ["current", "html", "css", "opf", "ncx", "all"];
const MAX_NAME_LENGTH = 100;

/**
 * The saved searches of this browser, by name: [{name, find, replace, regex, scope, caseSensitive, wholeWords,
 * dotAll, minimal}], the values of the form under a name. A value localStorage cannot give, or that does not parse,
 * is an empty list, and an entry that is not a search (another shape, an unknown scope) is left out: a damaged value
 * never breaks the panel.
 *
 * @returns {Array<object>}
 */
function readSavedSearches() {
    let parsed;
    try {
        parsed = JSON.parse(localStorage.getItem(SAVED_SEARCHES_KEY) ?? "[]");
    } catch {
        return [];
    }
    if (!Array.isArray(parsed)) {
        return [];
    }
    const searches = new Map();
    parsed.forEach(entry => {
        if (entry === null || typeof entry !== "object" || typeof entry.name !== "string" || entry.name.trim() === ""
            || typeof entry.find !== "string" || typeof entry.replace !== "string" || !SCOPES.includes(entry.scope)) {
            return;
        }
        const flag = key => typeof entry[key] === "boolean" ? entry[key] : DEFAULTS[key];
        searches.set(entry.name, {
            name: entry.name,
            find: entry.find,
            replace: entry.replace,
            regex: flag("regex"),
            scope: entry.scope,
            caseSensitive: flag("caseSensitive"),
            wholeWords: flag("wholeWords"),
            dotAll: flag("dotAll"),
            minimal: flag("minimal"),
        });
    });
    return [...searches.values()].sort((a, b) => a.name.localeCompare(b.name));
}

/**
 * Writes the saved searches; false when the browser refuses (storage full or disabled)
 */
function writeSavedSearches(searches) {
    try {
        localStorage.setItem(SAVED_SEARCHES_KEY, JSON.stringify(searches));
        return true;
    } catch {
        return false;
    }
}

/**
 * The values of the form that a saved search holds (its name aside)
 */
function formOf(search) {
    return Object.fromEntries(Object.keys(DEFAULTS).map(key => [key, search[key]]));
}

/**
 * The body of POST …/editor/search (EditorSearchInput) for the values of the form
 */
function requestOf(values, currentPath) {
    return {
        find: values.find,
        replace: values.replace,
        regex: values.regex,
        scope: values.scope,
        path: values.scope === "current" ? currentPath : null,
        case_sensitive: values.caseSensitive,
        whole_words: values.wholeWords,
        // Regex options only: a normal search ignores them on the server too
        dot_all: values.regex && values.dotAll,
        minimal: values.regex && values.minimal,
    };
}

/**
 * Line breaks and tabs made visible in a row of the table
 */
function visible(text) {
    return text.replace(/\n/g, "↵").replace(/\t/g, "⇥");
}

const sameForm = (a, b) => Object.keys(DEFAULTS).every(key => a[key] === b[key]);

function plural(count, word) {
    return `${count} ${word}${count === 1 ? "" : (word.endsWith("ch") ? "es" : "s")}`;
}

/**
 * Find and replace over the files of the book (README §6.11), like Sigil's, in the panel under the tabs:
 * - the form: what to find and what it becomes, normal or regex mode (PCRE2 on the server, Sigil's engine too),
 *   the scope (the current file, all HTML, CSS, the OPF, the NCX, every text file) and the options. As with Sigil's
 *   modes, Normal starts case insensitive and Regex case sensitive: switching the mode sets "Case sensitive", which
 *   can then be changed;
 * - Find is the dry run: the pending tabs are written first, then every match is listed with its file, line, the
 *   text around it and what it becomes. A click opens the file there; unticked rows are not replaced;
 * - Replace (all, or the ticked matches) asks for a confirmation and runs through runChange(): the tabs are written
 *   first, the server replaces in the files of the dry run only if none changed since (else it answers 409 and the
 *   search runs again), and the open tabs of the changed files reload. The search then runs again to show what is
 *   left;
 * - saved searches: "Save search…" keeps the form (search, replacement, mode, scope, options) under a name, in this
 *   browser's localStorage (private to it, the same list for every book; a name already used is replaced after a
 *   confirmation); picking one fills the form, and Replace then waits for Find as after any change of the form.
 *   The list shows the saved search the form holds, which the delete button deletes. One search at a time: saved
 *   searches are not run in a row.
 *
 * @param {?string} currentPath the file of the tab shown, for the "current file" scope
 */
export default function FindReplacePanel({ currentPath }) {
    const { bookId, filesByPath, flushAll, runChange, openAt } = useEditor();
    const api = useBackendApi();
    const { message, modal } = App.useApp();
    const { token } = theme.useToken();
    const findRef = React.useRef(null);

    const [values, setValues] = React.useState(() => remembered.get(bookId) ?? DEFAULTS);
    // The last dry run: the request it answers, its data, its rows with a key each
    const [result, setResult] = React.useState(null);
    const [error, setError] = React.useState(null);
    const [loading, setLoading] = React.useState(null);
    // Keys of the rows not to replace
    const [unticked, setUnticked] = React.useState(() => new Set());
    // The saved searches of this browser, and the name typed in the "Save search" dialog (null while it is closed)
    const [savedSearches, setSavedSearches] = React.useState(readSavedSearches);
    const [naming, setNaming] = React.useState(null);
    // The name of the saved search last picked or saved: two names may hold the same form
    const [pickedName, setPickedName] = React.useState(null);

    const change = React.useCallback(patch => setValues(current => {
        const next = { ...current, ...patch };
        remembered.set(bookId, next);
        return next;
    }), [bookId]);

    // Ctrl+Shift+F while the panel is open puts the cursor back in "Find" (the page opens the panel)
    React.useEffect(() => {
        const onKeyDown = event => {
            if ((event.ctrlKey || event.metaKey) && event.shiftKey && event.key.toLowerCase() === "f") {
                findRef.current?.focus({ cursor: "all" });
            }
        };
        window.addEventListener("keydown", onKeyDown);
        return () => window.removeEventListener("keydown", onKeyDown);
    }, []);

    // Another tab of this browser changed the saved searches
    React.useEffect(() => {
        const onStorage = event => {
            if (event.key === SAVED_SEARCHES_KEY || event.key === null) {
                setSavedSearches(readSavedSearches());
            }
        };
        window.addEventListener("storage", onStorage);
        return () => window.removeEventListener("storage", onStorage);
    }, []);

    // The saved search the form holds now, if any: the one last picked or saved first
    const currentSearch = savedSearches.find(search => search.name === pickedName && sameForm(search, values))
        ?? savedSearches.find(search => sameForm(search, values))
        ?? null;

    const storeSearches = React.useCallback(searches => {
        if (!writeSavedSearches(searches)) {
            message.error("This browser did not keep the saved searches (its storage is full or disabled).");
            return false;
        }
        setSavedSearches(readSavedSearches());
        return true;
    }, [message]);

    // A saved search fills the form: Replace then waits for Find, as after any change of the form
    const pickSearch = name => {
        const search = savedSearches.find(candidate => candidate.name === name);
        if (search) {
            setPickedName(name);
            change({ ...DEFAULTS, ...formOf(search) });
            findRef.current?.focus();
        }
    };

    const saveSearch = () => {
        const name = (naming ?? "").trim();
        if (name === "") {
            return;
        }
        // From what the storage holds now: another tab may have changed it
        const store = () => {
            if (storeSearches([...readSavedSearches().filter(search => search.name !== name), { name, ...formOf(values) }])) {
                message.success(`Search "${name}" saved in this browser`);
                setPickedName(name);
                setNaming(null);
            }
        };
        if (savedSearches.some(search => search.name === name)) {
            modal.confirm({
                icon: <ExclamationCircleFilled/>,
                title: `Replace the saved search "${name}"?`,
                content: "It takes the search, the replacement, the mode, the scope and the options of the form.",
                okText: "Replace",
                onOk: store,
            });
        } else {
            store();
        }
    };

    const deleteSearch = name => modal.confirm({
        icon: <ExclamationCircleFilled/>,
        title: `Delete the saved search "${name}"?`,
        okText: "Delete",
        okButtonProps: { danger: true },
        onOk: () => {
            storeSearches(readSavedSearches().filter(search => search.name !== name));
        },
    });

    const request = requestOf(values, currentPath);
    // The form no longer says what the results show: Replace would not do what the table says
    const stale = result !== null && JSON.stringify(request) !== JSON.stringify(result.request);
    const currentFile = currentPath ? filesByPath.get(currentPath) : null;
    const canSearch = values.find !== "" && (values.scope !== "current" || Boolean(currentFile?.text));

    const runSearch = React.useCallback(searchRequest => {
        setLoading("search");
        setError(null);
        // The search reads the working copy: the tabs are written first, so it sees what the user sees
        return flushAll()
            .catch(err => message.warning(`A tab could not be written, the search does not see its changes: ${err.response?.data?.detail ?? err.message}`, 6))
            .then(() => api.editor().request(bookId, "post", "/search", searchRequest))
            .then(res => {
                setResult({ request: searchRequest, data: res.data, rows: res.data.matches.map((row, key) => ({ ...row, key })) });
                setUnticked(new Set());
            }, err => {
                setResult(null);
                setError(err.response?.data?.detail ?? err.message ?? "The search failed.");
            })
            .finally(() => setLoading(null));
    }, [api, bookId, flushAll, message]);

    const search = () => {
        if (canSearch && loading === null) {
            runSearch(request);
        }
    };

    const rows = result?.rows ?? [];
    const toReplace = result ? result.data.total - unticked.size : 0;

    const replace = () => {
        // The matches unticked, by file, as numbered by the search
        const skipByPath = new Map();
        rows.filter(row => unticked.has(row.key)).forEach(row => {
            skipByPath.set(row.path, [...(skipByPath.get(row.path) ?? []), row.index]);
        });
        const files = result.data.files
            .map(file => ({ path: file.path, etag: file.etag, skip: skipByPath.get(file.path) ?? [] }))
            .filter(file => file.skip.length < result.data.files.find(other => other.path === file.path).count);
        const searchRequest = result.request;
        modal.confirm({
            icon: <ExclamationCircleFilled/>,
            title: `Replace ${plural(toReplace, "match")} in ${plural(files.length, "file")}?`,
            content: <Flex vertical gap={8}>
                <span>
                    {searchRequest.replace === "" ? "The matches are removed" : "The matches are replaced"} in the working
                    copy (the .epub changes at Save). The open tabs of these files reload and lose their undo history:
                    only Discard changes goes back.
                </span>
                {result.data.capped && <span>The table lists the first {rows.length} matches: the others are replaced too.</span>}
            </Flex>,
            okText: "Replace",
            onOk: () => {
                setLoading("replace");
                return runChange(() => api.editor().request(bookId, "post", "/replace", { search: searchRequest, files }))
                    .then(data => {
                        message.success(`${plural(data.result.replaced, "replacement")} in ${plural(data.changed.length, "file")}`);
                        return runSearch(searchRequest);
                    }, err => {
                        if (err.response?.status === 409) {
                            message.warning("Some files changed since the search: nothing was replaced. The search ran again, check the matches and replace again.", 8);
                            return runSearch(searchRequest);
                        }
                        message.error(err.response?.data?.detail ?? err.message ?? "The matches could not be replaced.", 8);
                    })
                    .finally(() => setLoading(null));
            },
        });
    };

    const scopes = [
        { value: "current", label: currentPath ? `Current file (${baseName(currentPath)})` : "Current file", disabled: !currentFile?.text },
        { value: "html", label: "All HTML files" },
        { value: "css", label: "All CSS files" },
        { value: "opf", label: "OPF" },
        { value: "ncx", label: "NCX" },
        { value: "all", label: "All text files" },
    ];

    const replacing = result !== null && result.request.replace !== "";
    const columns = [
        {
            key: "file",
            title: "File",
            width: 160,
            ellipsis: true,
            render: (_, row) => <span title={row.path}>{baseName(row.path)}</span>,
        },
        {
            key: "line",
            title: "Line",
            width: 80,
            render: (_, row) => `${row.line}:${row.column}`,
        },
        {
            key: "change",
            title: replacing ? "Match → replacement" : "Match",
            render: (_, row) => <span style={{ fontFamily: token.fontFamilyCode, whiteSpace: "pre-wrap", wordBreak: "break-all" }}>
                <Text type="secondary">{visible(row.before)}</Text>
                <span style={{
                    background: replacing ? token.colorErrorBg : token.colorWarningBg,
                    textDecoration: replacing ? "line-through" : "none",
                }}>{visible(row.match)}</span>
                {replacing && <span style={{ background: token.colorSuccessBg }}>{visible(row.replacement)}</span>}
                <Text type="secondary">{visible(row.after)}</Text>
            </span>,
        },
    ];

    const skipped = result?.data.skipped ?? [];

    return <Flex vertical style={{ height: "100%" }}>
        <Flex vertical gap={6} style={{ padding: 8, borderBottom: `${token.lineWidth}px ${token.lineType} ${token.colorSplit}` }}>
            <Flex gap={6} wrap>
                <Input
                    ref={findRef}
                    size="small"
                    autoFocus
                    allowClear
                    placeholder={values.regex ? "Find (PCRE regular expression)" : "Find"}
                    value={values.find}
                    onChange={event => change({ find: event.target.value })}
                    onPressEnter={search}
                    style={{ flex: "1 1 220px", fontFamily: token.fontFamilyCode }}
                    aria-label="Find"
                />
                <Input
                    size="small"
                    allowClear
                    placeholder={values.regex ? "Replace ($1 or \\1 for a group, \\n for a line break)" : "Replace"}
                    value={values.replace}
                    onChange={event => change({ replace: event.target.value })}
                    onPressEnter={search}
                    style={{ flex: "1 1 220px", fontFamily: token.fontFamilyCode }}
                    aria-label="Replace"
                />
            </Flex>
            <Flex gap={8} wrap align="center">
                <Segmented
                    size="small"
                    value={values.regex ? "regex" : "normal"}
                    // Sigil's Normal mode ignores case, its Regex mode does not
                    onChange={mode => change({ regex: mode === "regex", caseSensitive: mode === "regex" })}
                    options={[{ value: "normal", label: "Normal" }, { value: "regex", label: "Regex" }]}
                />
                <Select
                    size="small"
                    value={values.scope}
                    onChange={scope => change({ scope })}
                    options={scopes}
                    style={{ minWidth: 150 }}
                    popupMatchSelectWidth={false}
                    aria-label="Look in"
                />
                <Checkbox checked={values.caseSensitive} onChange={event => change({ caseSensitive: event.target.checked })}>Case sensitive</Checkbox>
                <Checkbox checked={values.wholeWords} onChange={event => change({ wholeWords: event.target.checked })}>Whole words</Checkbox>
                <Tooltip title={'Regex only: "." matches a line break too'}>
                    <Checkbox disabled={!values.regex} checked={values.dotAll} onChange={event => change({ dotAll: event.target.checked })}>Dot matches newline</Checkbox>
                </Tooltip>
                <Tooltip title="Regex only: every quantifier matches as little as it can, as Sigil's Minimal Match">
                    <Checkbox disabled={!values.regex} checked={values.minimal} onChange={event => change({ minimal: event.target.checked })}>Minimal match</Checkbox>
                </Tooltip>
                <Flex gap={6} style={{ marginLeft: "auto" }} wrap>
                    <Select
                        size="small"
                        placeholder="Saved searches"
                        value={currentSearch?.name ?? null}
                        onChange={pickSearch}
                        options={savedSearches.map(search => ({ value: search.name, label: search.name }))}
                        notFoundContent={<Text type="secondary">No saved search yet: "Save search…" keeps the form under a name, in this browser.</Text>}
                        style={{ minWidth: 150, maxWidth: 240 }}
                        popupMatchSelectWidth={false}
                        showSearch
                        aria-label="Saved searches"
                    />
                    <Tooltip title={currentSearch ? `Delete "${currentSearch.name}"` : "Pick a saved search to delete it"}>
                        <Button size="small" icon={<DeleteOutlined/>} onClick={() => deleteSearch(currentSearch.name)} disabled={!currentSearch} aria-label="Delete the saved search"/>
                    </Tooltip>
                    <Tooltip title="Keep this search under a name, in this browser">
                        <Button size="small" icon={<SaveOutlined/>} onClick={() => setNaming(currentSearch?.name ?? values.find.slice(0, MAX_NAME_LENGTH))} disabled={values.find === ""}>
                            Save search…
                        </Button>
                    </Tooltip>
                    <Tooltip title={values.scope === "current" && !currentFile?.text ? "Show a text file in a tab to search the current file" : null}>
                        <Button size="small" type="primary" icon={<SearchOutlined/>} onClick={search} loading={loading === "search"} disabled={!canSearch || loading === "replace"}>
                            Find
                        </Button>
                    </Tooltip>
                    <Tooltip title={stale ? "The search changed since these results: Find again first" : null}>
                        <Button
                            size="small"
                            danger
                            icon={<SwapOutlined/>}
                            onClick={replace}
                            loading={loading === "replace"}
                            disabled={result === null || stale || toReplace <= 0 || loading !== null}
                        >
                            {unticked.size > 0 ? `Replace ${toReplace}` : "Replace all"}
                        </Button>
                    </Tooltip>
                </Flex>
            </Flex>
        </Flex>
        <Modal
            open={naming !== null}
            title="Save the search"
            okText="Save"
            okButtonProps={{ disabled: (naming ?? "").trim() === "" }}
            onOk={saveSearch}
            onCancel={() => setNaming(null)}
            destroyOnHidden
        >
            <Flex vertical gap={8}>
                <Text type="secondary">
                    The search, the replacement, the mode, the scope and the options are kept under this name, in this
                    browser only (not on the server, nor on your other devices), for every book.
                </Text>
                <Input
                    autoFocus
                    placeholder="Name"
                    maxLength={MAX_NAME_LENGTH}
                    value={naming ?? ""}
                    onChange={event => setNaming(event.target.value)}
                    onPressEnter={saveSearch}
                    aria-label="Name of the saved search"
                />
            </Flex>
        </Modal>
        {error && <Alert type="error" showIcon banner title={error}/>}
        {result && <Flex gap={8} wrap align="center" style={{ padding: "4px 8px" }}>
            <Text type={stale ? "secondary" : undefined}>
                {plural(result.data.total, "match")} in {plural(result.data.files.length, "file")}
                {` (${plural(result.data.searched, "file")} searched)`}
                {result.data.capped && ` · the first ${rows.length} are listed, Replace all replaces the others too`}
                {unticked.size > 0 && ` · ${unticked.size} unticked`}
            </Text>
            {skipped.length > 0 && <Popover
                title="Not searched"
                content={<Flex vertical gap={4} style={{ maxWidth: 480 }}>
                    {skipped.map(file => <span key={file.path}><Text code>{file.path}</Text> {file.message}</span>)}
                </Flex>}
            >
                <Text type={skipped.some(file => file.reason === "error") ? "danger" : "warning"} style={{ cursor: "help" }}>
                    <WarningFilled/> {plural(skipped.length, "file")} skipped
                </Text>
            </Popover>}
            {stale && <Text type="secondary">· the search changed: Find again</Text>}
        </Flex>}
        <div style={{ flex: 1, minHeight: 0, overflow: "auto" }}>
            {result
                ? <Table
                    size="small"
                    rowKey="key"
                    columns={columns}
                    dataSource={rows}
                    loading={loading !== null}
                    pagination={false}
                    scroll={{ x: 640 }}
                    sticky
                    rowSelection={{
                        selectedRowKeys: rows.filter(row => !unticked.has(row.key)).map(row => row.key),
                        onChange: keys => {
                            const ticked = new Set(keys);
                            setUnticked(new Set(rows.filter(row => !ticked.has(row.key)).map(row => row.key)));
                        },
                    }}
                    locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="No matches"/> }}
                    onRow={row => ({
                        // A click on the checkbox ticks the row, anywhere else it opens the file at the match
                        onClick: event => {
                            if (!event.target.closest?.(".ant-table-selection-column")) {
                                openAt(row.path, { line: row.line, column: row.column });
                            }
                        },
                        style: { cursor: "pointer" },
                    })}
                />
                : !error && <Flex justify="center" align="center" style={{ height: "100%", padding: 16 }}>
                    <Text type="secondary">
                        Find lists every match first, with what it becomes: nothing changes until Replace.
                    </Text>
                </Flex>}
        </div>
    </Flex>;
}
