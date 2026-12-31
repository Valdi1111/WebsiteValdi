import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { baseName } from "@BooksBundle/components/editor/BookBrowser";
import { useEditor } from "@BooksBundle/components/editor/EditorContext";
import CodeEditor from "@CoreBundle/components/code-editor/CodeEditor";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { formatBytes } from "@CoreBundle/format-utils";
import { unifiedMergeView } from "@codemirror/merge";
import { ExclamationCircleFilled, FileSearchOutlined, HistoryOutlined, ReloadOutlined, RollbackOutlined } from "@ant-design/icons";
import { Alert, App, Button, Descriptions, Drawer, Empty, Flex, Segmented, Skeleton, Space, Spin, Tag, Tooltip, Typography, theme } from "antd";
import React from "react";

const { Text } = Typography;

/** How each status of GET …/editor/backup is shown: its tag and the words of the filter */
const STATUSES = {
    changed: { color: "orange", tag: "changed", filter: "Changed" },
    only_backup: { color: "blue", tag: "only in .bak", filter: "Only in .bak" },
    only_copy: { color: "purple", tag: "only in working copy", filter: "Only in working copy" },
};

/**
 * The text of a file as the editor shows it (TextFileEditor's decode(): UTF-8, the byte order mark left out, "\n"
 * line breaks); utf8 is false when the bytes are not valid UTF-8 (the diff is then not shown)
 *
 * @param {ArrayBuffer} buffer
 * @returns {{text: string, utf8: boolean}}
 */
function decode(buffer) {
    try {
        return { text: new TextDecoder("utf-8", { fatal: true }).decode(buffer).replace(/\r\n?/g, "\n"), utf8: true };
    } catch {
        return { text: "", utf8: false };
    }
}

const keyOf = file => `${file.status}:${file.path}`;

/**
 * The server's reason for a failed request: with responseType "arraybuffer" its JSON body {detail} arrives as bytes
 */
function errorDetail(err) {
    let data = err.response?.data;
    if (data instanceof ArrayBuffer) {
        try {
            data = JSON.parse(new TextDecoder().decode(data));
        } catch {
            data = null;
        }
    }
    return data?.detail ?? err.message ?? "The file could not be read.";
}

/**
 * "Compare with backup (.bak)" of the EPUB editor (README §6.17), a drawer on the right:
 * - the .bak is the book as it was before the first Save of the editor session that wrote it (the editor's one
 *   checkpoint): its date and size, or a note that the book has none yet;
 * - the files that differ between the .bak and the working copy, with their status (changed, only in the .bak, only
 *   in the working copy) and a filter; the pending tabs are written first (flushAll()), so the comparison sees what
 *   the user sees;
 * - a click shows the file: for a text file changed, the unified diff of @codemirror/merge, read-only (the working
 *   copy's text, with what the .bak has instead in red above it, what the working copy has instead in green, the
 *   unchanged stretches folded); for a text file on one side only, its text; for any other file, the sizes;
 * - Restore this file and Restore the whole book, after a confirmation, through runChange(): the server writes the
 *   working copy only (Save puts it into the .epub, Discard changes drops it with the other unsaved changes), and
 *   the open tabs of the files it wrote reload, those of the files it deleted close. The comparison is read again
 *   after.
 *
 * @param {boolean} open
 * @param {() => void} onClose
 */
export default function BackupDrawer({ open, onClose }) {
    const api = useBackendApi();
    const { bookId, state, flushAll, runChange, openAt } = useEditor();
    const { message, modal } = App.useApp();
    const { token } = theme.useToken();
    const { isMobile, size, resizable } = useDrawerSize("min(1100px, 95vw)");

    const [comparison, setComparison] = React.useState(null);
    const [loading, setLoading] = React.useState(false);
    const [error, setError] = React.useState(null);
    const [filter, setFilter] = React.useState("all");
    const [selected, setSelected] = React.useState(null);
    // The file shown: {key, loading} | {key, backup?: {text, utf8}, copy?: {text, utf8}} | {key, error}
    const [shown, setShown] = React.useState(null);
    const [restoring, setRestoring] = React.useState(null);

    // Each comparison asked gets a number: only the answer of the last one is shown
    const loads = React.useRef(0);
    const load = React.useCallback(() => {
        const current = ++loads.current;
        setLoading(true);
        setError(null);
        // The tabs first: the comparison reads the working copy
        flushAll()
            .catch(err => message.warning(`A tab could not be written, the comparison does not see its changes: ${err.response?.data?.detail ?? err.message}`, 6))
            .then(() => api.editor().request(bookId, "GET", "/backup"))
            .then(
                res => current === loads.current && setComparison(res.data),
                err => current === loads.current && setError(err.response?.data?.detail ?? err.message ?? "The .bak could not be read."),
            )
            .finally(() => current === loads.current && setLoading(false));
    }, [api, bookId, flushAll, message]);

    React.useEffect(() => {
        if (open) {
            load();
        } else {
            ++loads.current;
            setComparison(null);
            setSelected(null);
            setShown(null);
            setFilter("all");
        }
    }, [open, load]);

    const files = React.useMemo(() => comparison?.files ?? [], [comparison]);
    const selectedFile = files.find(file => keyOf(file) === selected) ?? null;

    // The sides of the file shown, read when it is selected (text files only), and again with each comparison read
    // again (files is then a new list): a restore may have changed them
    React.useEffect(() => {
        const file = files.find(candidate => keyOf(candidate) === selected);
        if (!file) {
            setShown(null);
            return;
        }
        const key = keyOf(file);
        if (!file.text) {
            setShown({ key });
            return;
        }
        let active = true;
        setShown({ key, loading: true });
        const config = { responseType: "arraybuffer" };
        Promise.all([
            file.backup_path !== null
                ? api.editor().request(bookId, "GET", `/backup/files/${api.editor().encodePath(file.backup_path)}`, undefined, config).then(res => decode(res.data))
                : null,
            file.status !== "only_backup" ? api.editor().readFile(bookId, file.path).then(res => decode(res.data)) : null,
        ]).then(([backup, copy]) => {
            if (active) {
                // nonce: a new CodeMirror for each text read (it keeps its own document otherwise)
                setShown({ key, backup, copy, nonce: Date.now() });
            }
        }, err => {
            if (active) {
                setShown({ key, error: errorDetail(err) });
            }
        });
        return () => {
            active = false;
        };
    }, [api, bookId, selected, files]);

    const diffExtensions = React.useMemo(() => shown?.backup?.utf8 && shown?.copy?.utf8 ? [unifiedMergeView({
        original: shown.backup.text,
        mergeControls: false,
        collapseUnchanged: { margin: 3, minSize: 6 },
    })] : undefined, [shown]);

    const counts = React.useMemo(() => {
        const result = { changed: 0, only_backup: 0, only_copy: 0 };
        files.forEach(file => {
            result[file.status] += 1;
        });
        return result;
    }, [files]);
    const listed = filter === "all" ? files : files.filter(file => file.status === filter);

    const restore = React.useCallback((body, done) => {
        setRestoring(body.all ? "all" : body.paths[0]);
        return runChange(() => api.editor().request(bookId, "POST", "/backup/restore", body))
            .then(data => {
                const { restored = [], added = [], deleted = [] } = data.result ?? {};
                const parts = [
                    restored.length > 0 && `${restored.length} file(s) restored`,
                    added.length > 0 && `${added.length} added back`,
                    deleted.length > 0 && `${deleted.length} deleted`,
                ].filter(Boolean);
                if (parts.length > 0) {
                    message.success(`${parts.join(", ")} in the working copy: Save writes them into the .epub`);
                } else {
                    message.info("Nothing to restore: the working copy already has the .bak's content.");
                }
                done?.();
            }, err => message.error(err.response?.data?.detail ?? err.message ?? "The .bak could not be restored.", 8))
            .finally(() => {
                setRestoring(null);
                load();
            });
    }, [api, bookId, runChange, message, load]);

    const restoreFile = file => modal.confirm({
        icon: <RollbackOutlined/>,
        title: `Restore ${baseName(file.backup_path)} from the .bak?`,
        content: <Flex vertical gap={8}>
            {file.status === "changed"
                ? <span>Its content in the working copy is replaced by the content it has in the .bak. Its open tab reloads and loses its undo history.</span>
                : <span>
                    It is added back into the working copy as <Text code>{file.backup_path}</Text>. If the package
                    document no longer lists it, restore the package document too (or the whole book): the Book
                    Browser flags the files outside the manifest.
                </span>}
            <span>Only the working copy changes: Save writes it into the .epub, Discard changes drops it with every other unsaved change.</span>
        </Flex>,
        okText: "Restore",
        onOk: () => restore({ paths: [file.backup_path] }),
    });

    const restoreAll = () => modal.confirm({
        icon: <ExclamationCircleFilled/>,
        title: "Restore the whole book from the .bak?",
        content: <Flex vertical gap={8}>
            <span>The working copy becomes the book of the .bak:</span>
            <ul style={{ margin: 0, paddingInlineStart: 20 }}>
                <li>{counts.changed} changed file(s) take the .bak's content;</li>
                <li>{counts.only_backup} file(s) only in the .bak are added back;</li>
                <li>{counts.only_copy} file(s) only in the working copy are deleted.</li>
            </ul>
            <span>
                Every change made since the .bak is gone from the working copy, and the open tabs of these files reload
                or close. Only the working copy changes: Save writes it into the .epub, Discard changes drops it with
                every other unsaved change.
            </span>
        </Flex>,
        okText: "Restore the whole book",
        okButtonProps: { danger: true },
        onOk: () => restore({ all: true }, () => setSelected(null)),
    });

    let body;
    if (error) {
        body = <Alert type="error" showIcon title="The .bak cannot be compared" description={error}/>;
    } else if (!comparison) {
        body = <Skeleton active paragraph={{ rows: 8 }}/>;
    } else if (!comparison.exists) {
        body = <Empty
            image={Empty.PRESENTED_IMAGE_SIMPLE}
            description={<span>
                This book has no <Text code>{comparison.name}</Text> yet: it is written at the first Save of an editor
                session, with the book as it was before that Save.
            </span>}
        />;
    } else {
        body = <Flex vertical gap={12}>
            <Flex vertical gap={4}>
                <Text>
                    <Text code>{comparison.name}</Text>
                    {` · ${formatBytes(comparison.size)} · written ${new Date(comparison.modified).toLocaleString()}`}
                </Text>
                <Text type="secondary">
                    The .bak is the book as it was before the first Save of the editor session that wrote it.
                    {state?.last_saved
                        ? " This session wrote it: it is the book as it was before this session."
                        : " This session has not saved yet: its first Save replaces this .bak with the .epub as it is now."}
                </Text>
            </Flex>
            {files.length === 0
                ? <Alert type="success" showIcon title={`The working copy has the .bak's content (${comparison.identical} identical file(s)).`}/>
                : <>
                    <Flex gap={8} wrap align="center">
                        <Segmented
                            size="small"
                            value={filter}
                            onChange={setFilter}
                            options={[
                                { value: "all", label: `All (${files.length})` },
                                ...Object.entries(STATUSES).map(([status, { filter: label }]) => ({ value: status, label: `${label} (${counts[status]})`, disabled: counts[status] === 0 })),
                            ]}
                        />
                        <Text type="secondary">{comparison.identical} identical file(s) not listed</Text>
                    </Flex>
                    <Flex gap={12} wrap>
                        <Flex vertical gap={2} style={{ flex: "0 1 300px", minWidth: 200, maxHeight: "70vh", overflow: "auto" }}>
                            {listed.map(file => <Flex
                                key={keyOf(file)}
                                vertical
                                gap={2}
                                onClick={() => setSelected(keyOf(file))}
                                style={{
                                    padding: "4px 8px",
                                    borderRadius: token.borderRadiusSM,
                                    cursor: "pointer",
                                    background: keyOf(file) === selected ? token.controlItemBgActive : undefined,
                                }}
                            >
                                <Flex align="center" gap={6}>
                                    <Text ellipsis={{ tooltip: file.path }} style={{ flex: 1, minWidth: 0 }}>{baseName(file.path)}</Text>
                                    <Tag color={STATUSES[file.status].color} style={{ marginInlineEnd: 0 }}>{STATUSES[file.status].tag}</Tag>
                                </Flex>
                                <Text type="secondary" style={{ fontSize: token.fontSizeSM }} ellipsis>{file.path}</Text>
                            </Flex>)}
                        </Flex>
                        <Flex vertical gap={8} style={{ flex: "1 1 480px", minWidth: 0 }}>
                            {selectedFile
                                ? <FileView
                                    file={selectedFile}
                                    shown={shown?.key === keyOf(selectedFile) ? shown : null}
                                    diffExtensions={diffExtensions}
                                    restoring={restoring}
                                    onRestore={() => restoreFile(selectedFile)}
                                    onOpen={() => openAt(selectedFile.path)}
                                />
                                : <Flex justify="center" align="center" style={{ minHeight: 160 }}>
                                    <Text type="secondary">Choose a file to see how it differs.</Text>
                                </Flex>}
                        </Flex>
                    </Flex>
                </>}
        </Flex>;
    }

    return <Drawer
        open={open}
        onClose={onClose}
        placement="right"
        size={size}
        resizable={resizable}
        destroyOnHidden
        title={<Space><HistoryOutlined/>Compare with backup (.bak)</Space>}
        extra={<Space>
            <Tooltip title="Compare again"><Button icon={<ReloadOutlined/>} onClick={load} loading={loading} disabled={restoring !== null} aria-label="Compare again"/></Tooltip>
            <Button
                danger
                icon={<RollbackOutlined/>}
                onClick={restoreAll}
                loading={restoring === "all"}
                disabled={!comparison?.exists || files.length === 0 || loading || restoring !== null}
                aria-label="Restore the whole book"
            >
                {isMobile ? null : "Restore the whole book…"}
            </Button>
        </Space>}
    >
        {body}
    </Drawer>;
}

/**
 * One file of the comparison: its sizes, its actions, and its diff or text
 */
function FileView({ file, shown, diffExtensions, restoring, onRestore, onOpen }) {
    const { token } = theme.useToken();

    let content;
    if (!file.text) {
        content = <Text type="secondary">Not a text file: compare the sizes, or open it from the working copy.</Text>;
    } else if (!shown || shown.loading) {
        content = <Flex justify="center" align="center" style={{ height: "100%" }}><Spin/></Flex>;
    } else if (shown.error) {
        content = <Alert type="error" showIcon title="The file could not be read" description={shown.error}/>;
    } else if ((shown.backup && !shown.backup.utf8) || (shown.copy && !shown.copy.utf8)) {
        content = <Alert type="warning" showIcon title="Its bytes are not UTF-8: only the sizes are compared."/>;
    } else if (file.status === "changed") {
        content = <CodeEditor key={shown.nonce} value={shown.copy.text} fileName={file.path} readOnly lineWrapping extensions={diffExtensions}/>;
    } else {
        const side = file.status === "only_backup" ? shown.backup : shown.copy;
        content = <CodeEditor key={shown.nonce} value={side.text} fileName={file.path} readOnly lineWrapping/>;
    }

    const caption = {
        changed: "The working copy's text: what the .bak has instead in red, what the working copy has instead in green, the unchanged parts folded.",
        only_backup: "Only in the .bak: its text there. Restore this file adds it back to the working copy.",
        only_copy: "Only in the working copy: Restore the whole book deletes it.",
    }[file.status];

    return <>
        <Descriptions
            size="small"
            column={{ xs: 1, sm: 2 }}
            items={[
                { key: "path", label: "File", span: 2, children: <Text code style={{ wordBreak: "break-all" }}>{file.path}</Text> },
                ...(file.backup_path !== null && file.backup_path !== file.path
                    ? [{ key: "backup_path", label: "In the .bak", span: 2, children: <Text code style={{ wordBreak: "break-all" }}>{file.backup_path}</Text> }]
                    : []),
                { key: "backup_size", label: "Size in the .bak", children: <span style={{ whiteSpace: "nowrap" }}>{file.backup_size === null ? "—" : formatBytes(file.backup_size)}</span> },
                { key: "size", label: "Size in the working copy", children: <span style={{ whiteSpace: "nowrap" }}>{file.size === null ? "—" : formatBytes(file.size)}</span> },
            ]}
        />
        <Flex gap={8} wrap align="center">
            <Tooltip title={file.status === "only_copy" ? "The .bak has no such file: Restore the whole book deletes it" : null}>
                <Button
                    size="small"
                    icon={<RollbackOutlined/>}
                    onClick={onRestore}
                    loading={restoring === file.backup_path}
                    disabled={file.status === "only_copy" || restoring !== null}
                >
                    Restore this file…
                </Button>
            </Tooltip>
            {file.status !== "only_backup" && <Button size="small" icon={<FileSearchOutlined/>} onClick={onOpen}>Open in a tab</Button>}
            <Text type="secondary" style={{ fontSize: token.fontSizeSM }}>{caption}</Text>
        </Flex>
        <div style={{
            height: file.text ? "60vh" : "auto",
            padding: file.text ? 0 : 12,
            border: `${token.lineWidth}px ${token.lineType} ${token.colorBorderSecondary}`,
            borderRadius: token.borderRadius,
            overflow: "hidden",
        }}>
            {content}
        </div>
    </>;
}
