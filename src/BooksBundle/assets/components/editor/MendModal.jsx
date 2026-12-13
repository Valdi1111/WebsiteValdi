import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { baseName } from "@BooksBundle/components/editor/BookBrowser";
import { useEditor } from "@BooksBundle/components/editor/EditorContext";
import CodeEditor from "@CoreBundle/components/code-editor/CodeEditor";
import { unifiedMergeView } from "@codemirror/merge";
import { CheckCircleFilled, CloseCircleFilled, LoadingOutlined } from "@ant-design/icons";
import { Alert, App, Button, Checkbox, Flex, Modal, Spin, Typography, theme } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * Mend with its diff (README §6.9): Sigil's Mend, shown before it is written.
 *
 * - The files on the left (when there is more than one), each with a box to leave it out; on the right the diff of
 *   the selected one: the mended text, with what Mend removes in red above what it writes in green and the
 *   unchanged stretches folded (the unified view of @codemirror/merge, read-only).
 * - Each file's preview is asked when it is first shown (POST …/editor/mend/preview with its path), after the
 *   pending tabs are written once: the server reads the working copy. A file Mend cannot repair says why.
 * - Apply (POST …/editor/mend, through runChange: the tabs are written first, the tabs of the mended files reload
 *   after) sends each file with the ETag of its preview, or of the check for a file not looked at: the server
 *   writes only the files still as they were then, and tells why it left the others.
 *
 * @param {?Array<{path: string, etag?: string}>} files the files to mend (etag: the sha1 the check saw); null while
 *   the dialog is closed
 * @param {() => void} onClose
 * @param {() => void} [onApplied] after Mend was written
 */
export default function MendModal({ files, onClose, onApplied }) {
    const api = useBackendApi();
    const { bookId, flushAll, runChange } = useEditor();
    const { message } = App.useApp();
    const { token } = theme.useToken();
    // path => {loading: true} | {file: {path, etag, original, mended}} | {reason}
    const [previews, setPreviews] = React.useState({});
    const [selected, setSelected] = React.useState(null);
    const [excluded, setExcluded] = React.useState(() => new Set());
    const [applying, setApplying] = React.useState(false);
    // The pending tabs, written once per opening before the first preview; and which opening an answer belongs to
    const flushedRef = React.useRef(null);
    const openingRef = React.useRef(0);

    React.useEffect(() => {
        openingRef.current += 1;
        setPreviews({});
        setExcluded(new Set());
        setSelected(files?.[0]?.path ?? null);
        flushedRef.current = files ? flushAll().catch(() => {}) : null;
    }, [files, flushAll]);

    // The preview of the selected file, asked the first time it is shown
    const preview = selected ? previews[selected] : undefined;
    React.useEffect(() => {
        if (!selected || preview || !flushedRef.current) {
            return;
        }
        const opening = openingRef.current;
        const answer = value => {
            if (openingRef.current === opening) {
                setPreviews(current => ({ ...current, [selected]: value }));
            }
        };
        answer({ loading: true });
        flushedRef.current
            .then(() => api.editor().request(bookId, "POST", "/mend/preview", { paths: [selected] }))
            .then(res => {
                const file = res.data.files[0];
                answer(file ? { file } : { reason: res.data.skipped[0]?.reason ?? "Nothing to mend." });
            }, err => answer({ reason: err.response?.data?.detail ?? "The preview could not be made." }));
    }, [api, bookId, selected, preview]);

    const diffExtensions = React.useMemo(() => preview?.file ? [unifiedMergeView({
        original: preview.file.original,
        mergeControls: false,
        collapseUnchanged: { margin: 3, minSize: 6 },
    })] : undefined, [preview]);

    // What Apply sends: the files kept, that Mend did not refuse, with the ETag they were seen with
    const targets = (files ?? [])
        .filter(file => !excluded.has(file.path) && !previews[file.path]?.reason)
        .map(file => ({ path: file.path, etag: previews[file.path]?.file?.etag ?? file.etag }))
        .filter(file => file.etag);

    const apply = () => {
        setApplying(true);
        runChange(() => api.editor().request(bookId, "POST", "/mend", { files: targets }))
            .then(data => {
                const { mended = [], skipped = [] } = data.result ?? {};
                if (mended.length > 0) {
                    message.success(`Mend repaired ${mended.length} file(s)`);
                }
                skipped.forEach(file => message.warning(`${baseName(file.path)}: ${file.reason}`, 8));
                onApplied?.();
                onClose();
            }, err => message.error(err.response?.data?.detail ?? err.message ?? "Mend could not be written."))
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

    const statusIcon = path => {
        const state = previews[path];
        if (state?.loading) {
            return <LoadingOutlined/>;
        }
        if (state?.reason) {
            return <CloseCircleFilled style={{ color: token.colorError }}/>;
        }
        return state?.file ? <CheckCircleFilled style={{ color: token.colorSuccess }}/> : null;
    };

    let diff;
    if (!preview || preview.loading) {
        diff = <Flex justify="center" align="center" style={{ height: "100%" }}><Spin/></Flex>;
    } else if (preview.reason) {
        diff = <Alert type="warning" showIcon title="Mend leaves this file as it is" description={preview.reason} style={{ margin: 16 }}/>;
    } else {
        diff = <CodeEditor key={selected} value={preview.file.mended} fileName={selected} readOnly lineWrapping extensions={diffExtensions}/>;
    }

    const count = files?.length ?? 0;
    return <Modal
        open={files !== null}
        title={count === 1 ? `Mend ${baseName(files[0].path)}` : `Mend ${count} files`}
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
        <Text type="secondary">
            The file as Mend would write it: what it removes in red, what it writes in green, the unchanged parts
            folded. Nothing is written before Apply; after it, the tab's Undo no longer reaches the text before Mend.
        </Text>
        <Flex gap={12} wrap style={{ marginTop: 12 }}>
            {count > 1 && <Flex vertical gap={2} style={{ flex: "0 1 240px", minWidth: 180, maxHeight: "60vh", overflow: "auto" }}>
                {files.map(file => <Flex
                    key={file.path}
                    align="center"
                    gap={6}
                    onClick={() => setSelected(file.path)}
                    style={{
                        padding: "4px 8px",
                        borderRadius: token.borderRadiusSM,
                        cursor: "pointer",
                        background: file.path === selected ? token.controlItemBgActive : undefined,
                    }}
                >
                    <Checkbox
                        checked={!excluded.has(file.path) && !previews[file.path]?.reason}
                        disabled={Boolean(previews[file.path]?.reason)}
                        onClick={event => event.stopPropagation()}
                        onChange={event => toggle(file.path, event.target.checked)}
                    />
                    <Text ellipsis={{ tooltip: file.path }} style={{ flex: 1, minWidth: 0 }}>{baseName(file.path)}</Text>
                    {statusIcon(file.path)}
                </Flex>)}
            </Flex>}
            <div style={{
                flex: "1 1 480px",
                minWidth: 0,
                height: "60vh",
                border: `${token.lineWidth}px ${token.lineType} ${token.colorBorderSecondary}`,
                borderRadius: token.borderRadius,
                overflow: "hidden",
            }}>
                {diff}
            </div>
        </Flex>
    </Modal>;
}
