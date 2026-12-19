import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { baseName } from "@BooksBundle/components/editor/BookBrowser";
import { useEditor } from "@BooksBundle/components/editor/EditorContext";
import CodeEditor from "@CoreBundle/components/code-editor/CodeEditor";
import { unifiedMergeView } from "@codemirror/merge";
import { Alert, App, Button, Checkbox, Empty, Flex, Modal, Spin, Typography, theme } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * How many rules a list of removed entries holds: the blocks left empty ("@media print") are not rules
 */
function ruleCount(removed) {
    return removed.filter(entry => !entry.selector.startsWith("@")).length;
}

/**
 * The cleanup of the unused CSS rules (README §6.16), shown before it is written, as Mend's diff (MendModal):
 *
 * - one preview for every style sheet (POST …/editor/reports/css-cleanup/preview), after the pending tabs are written:
 *   the server reads every page once to know the classes they use. While a page cannot be read or is not well-formed
 *   it refuses, with the reason;
 * - the style sheets on the left, each with a box to leave it out and how many rules go; on the right the rules that
 *   go and the diff of the selected one: the unified view of @codemirror/merge in a read-only CodeEditor, what goes
 *   in red, the unchanged stretches folded. The style sheets left as they are (CSS reads them with errors, not read)
 *   are listed with their reason, and a book with scripts (files, or inline in pages) gets a warning: a script may
 *   set classes no report sees;
 * - Apply (POST …/editor/reports/css-cleanup, through runChange: the tabs are written first, the tabs of the cleaned
 *   files reload after) sends each style sheet kept with the ETag of the preview and the sha1 of what it would write:
 *   the server cleans it again and writes only the files still as they were, whose cleanup is still the one shown,
 *   and tells why it left the others.
 *
 * @param {boolean} open
 * @param {() => void} onClose
 * @param {() => void} [onApplied] after the cleanup was written
 */
export default function CssCleanupModal({ open, onClose, onApplied }) {
    const api = useBackendApi();
    const { bookId, flushAll, runChange } = useEditor();
    const { message } = App.useApp();
    const { token } = theme.useToken();
    // {files, skipped} | {error}; null while it is asked
    const [preview, setPreview] = React.useState(null);
    const [selected, setSelected] = React.useState(null);
    const [excluded, setExcluded] = React.useState(() => new Set());
    const [applying, setApplying] = React.useState(false);

    React.useEffect(() => {
        setPreview(null);
        setExcluded(new Set());
        if (!open) {
            return;
        }
        let active = true;
        flushAll()
            .catch(() => message.warning("A tab could not be written: the preview reads the files as the working copy has them."))
            .then(() => api.editor().request(bookId, "POST", "/reports/css-cleanup/preview"))
            .then(res => {
                if (active) {
                    setPreview(res.data);
                    setSelected(res.data.files[0]?.path ?? null);
                }
            }, err => active && setPreview({ error: err.response?.data?.detail ?? err.message ?? "The cleanup could not be previewed." }));
        return () => {
            active = false;
        };
    }, [open, api, bookId, flushAll, message]);

    const files = preview?.files ?? [];
    const file = files.find(item => item.path === selected) ?? null;
    const diffExtensions = React.useMemo(() => file ? [unifiedMergeView({
        original: file.original,
        mergeControls: false,
        collapseUnchanged: { margin: 3, minSize: 6 },
    })] : undefined, [file]);
    const targets = files.filter(item => !excluded.has(item.path)).map(item => ({ path: item.path, etag: item.etag, cleaned_etag: item.cleaned_etag }));

    const apply = () => {
        setApplying(true);
        runChange(() => api.editor().request(bookId, "POST", "/reports/css-cleanup", { files: targets }))
            .then(data => {
                const { cleaned = [], skipped = [] } = data.result ?? {};
                if (cleaned.length > 0) {
                    const rules = cleaned.reduce((total, item) => total + item.removed, 0);
                    message.success(`${rules} rule(s) removed from ${cleaned.length} style sheet(s)`);
                }
                skipped.forEach(item => message.warning(`${baseName(item.path)}: ${item.reason}`, 8));
                onApplied?.();
                onClose();
            }, err => message.error(err.response?.data?.detail ?? err.message ?? "The cleanup could not be written."))
            .finally(() => setApplying(false));
    };

    const toggle = (path, included) => setExcluded(current => {
        const next = new Set(current);
        if (included) {
            next.delete(path);
        } else {
            next.add(path);
        }
        return next;
    });

    let body;
    if (!preview) {
        body = <Flex justify="center" style={{ padding: 48 }}><Spin/></Flex>;
    } else if (preview.error) {
        body = <Alert type="warning" showIcon title="The unused rules cannot be removed" description={preview.error}/>;
    } else if (files.length === 0) {
        body = <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="No style sheet has a rule that only unused classes need"/>;
    } else {
        body = <Flex gap={12} wrap>
            <Flex vertical gap={2} style={{ flex: "0 1 240px", minWidth: 180, maxHeight: "60vh", overflow: "auto" }}>
                {files.map(item => <Flex
                    key={item.path}
                    align="center"
                    gap={6}
                    onClick={() => setSelected(item.path)}
                    style={{
                        padding: "4px 8px",
                        borderRadius: token.borderRadiusSM,
                        cursor: "pointer",
                        background: item.path === selected ? token.controlItemBgActive : undefined,
                    }}
                >
                    <Checkbox
                        checked={!excluded.has(item.path)}
                        onClick={event => event.stopPropagation()}
                        onChange={event => toggle(item.path, event.target.checked)}
                    />
                    <Text ellipsis={{ tooltip: item.path }} style={{ flex: 1, minWidth: 0 }}>{baseName(item.path)}</Text>
                    <Text type="secondary">{ruleCount(item.removed)}</Text>
                </Flex>)}
            </Flex>
            <Flex vertical gap={6} style={{ flex: "1 1 480px", minWidth: 0 }}>
                {file && <Text type="secondary" ellipsis={{ tooltip: file.removed.map(entry => `${entry.selector} (line ${entry.line})`).join("\n") }}>
                    Removes: {file.removed.map(entry => `${entry.selector} (line ${entry.line})`).join(", ")}
                </Text>}
                <div style={{
                    height: "55vh",
                    border: `${token.lineWidth}px ${token.lineType} ${token.colorBorderSecondary}`,
                    borderRadius: token.borderRadius,
                    overflow: "hidden",
                }}>
                    {file && <CodeEditor key={file.path} value={file.cleaned} fileName={file.path} readOnly lineWrapping extensions={diffExtensions}/>}
                </div>
            </Flex>
        </Flex>;
    }

    const skipped = preview?.skipped ?? [];
    const scripts = preview?.scripts ?? [];
    return <Modal
        open={open}
        title="Remove the unused CSS rules"
        width={1100}
        onCancel={onClose}
        destroyOnHidden
        footer={[
            <Button key="cancel" onClick={onClose}>Cancel</Button>,
            <Button key="apply" type="primary" onClick={apply} loading={applying} disabled={targets.length === 0}>
                Apply to {targets.length} file(s)
            </Button>,
        ]}
    >
        <Flex vertical gap={12}>
            <Text type="secondary">
                The rules whose every selector needs a class that no page uses, and the @media or @supports blocks they
                leave empty, go from the style sheets; every other byte stays. The &lt;style&gt; elements of the pages
                are left as they are. Nothing is written before Apply; after it, the tab's Undo no longer reaches the
                text before the cleanup.
            </Text>
            {scripts.length > 0 && <Alert
                type="warning"
                showIcon
                title={`The book has scripts: ${scripts.slice(0, 3).map(baseName).join(", ")}${scripts.length > 3 ? "…" : ""}`}
                description="A script may set classes no report can see: check that the rules removed are not needed by one."
            />}
            {body}
            {skipped.length > 0 && <Alert
                type="info"
                showIcon
                title={`${skipped.length} style sheet(s) left as they are`}
                description={<ul style={{ margin: 0, paddingInlineStart: 20 }}>
                    {skipped.map(item => <li key={item.path}>{baseName(item.path)}: {item.reason}</li>)}
                </ul>}
            />}
        </Flex>
    </Modal>;
}
