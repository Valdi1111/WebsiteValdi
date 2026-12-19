import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { useEditor } from "@BooksBundle/components/editor/EditorContext";
import { errorText, FileRows } from "@BooksBundle/components/editor/FileOperations";
import { WarningFilled } from "@ant-design/icons";
import { Alert, App, Button, Flex, Modal, Spin, Table, Tag, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * Last segment of a path
 */
function baseName(path) {
    return String(path ?? "").split("/").pop();
}

/**
 * Whether a file of the state is a page that may be merged: an XHTML page of the manifest in the spine, not the
 * navigation document (the server refuses the others)
 */
export function isMergeablePage(file) {
    return file.in_manifest && file.media_type === "application/xhtml+xml" && !file.nav
        && file.spine_index !== null && file.spine_index !== undefined;
}

/**
 * Split at the cursor and merge pages, like Sigil's (README §6.18): the requests and their dialogs. Both write the
 * pending tabs first, show what the server's preview says (it writes nothing), and change the book through
 * runChange() of the editor page, so the tab of the page split or merged into reloads and the tabs of the merged
 * pages close. Afterwards a notification suggests generating the table of contents again.
 *
 * - split(path, line, column): the cursor's line and column, from 1, the column in UTF-16 units of the line as
 *   CodeMirror counts (pos - line.from + 1);
 * - merge(paths): the pages, in any order: the server merges them in spine order into the first one.
 *
 * Call it from a component inside the editor page's EditorContext (the Book Browser, SplitAtCursor).
 *
 * @param {?() => void} [onSuggestToc] opens the table of contents tool (the notification's button); without it the
 *   notification only says where the tool is
 * @returns {{split: (path: string, line: number, column: number) => void, merge: (paths: string[]) => void, element: React.ReactNode}}
 *   split and merge stay the same functions from one render to the next; element holds the dialogs
 */
export function useSplitMerge({ onSuggestToc } = {}) {
    const api = useBackendApi();
    const { bookId } = useEditor();
    const { notification } = App.useApp();
    // The dialog open: {action: "split", path, line, column} | {action: "merge", paths}, a new object each time
    const [dialog, setDialog] = React.useState(null);
    const close = React.useCallback(() => setDialog(null), []);

    const request = React.useCallback(
        (method, path, data) => () => api.editor().request(bookId, method, path, data),
        [api, bookId],
    );

    const suggestToc = React.useCallback(what => {
        const key = `split-merge-toc-${Date.now()}`;
        notification.info({
            key,
            title: "Table of contents",
            description: onSuggestToc
                ? `${what} The table of contents may need to be generated again from the headings.`
                : `${what} The table of contents may need to be generated again from the headings (Tools → Table of contents…).`,
            actions: onSuggestToc && <Button size="small" type="primary" onClick={() => {
                notification.destroy(key);
                onSuggestToc();
            }}>
                Table of contents…
            </Button>,
            duration: 10,
        });
    }, [notification, onSuggestToc]);

    const split = React.useCallback((path, line, column) => setDialog({ action: "split", path, line, column }), []);
    const merge = React.useCallback(paths => setDialog({ action: "merge", paths: [...paths] }), []);

    const element = <>
        <SplitDialog request={dialog?.action === "split" ? dialog : null} onClose={close} call={request} onDone={suggestToc}/>
        <MergeDialog request={dialog?.action === "merge" ? dialog : null} onClose={close} call={request} onDone={suggestToc}/>
    </>;

    return { split, merge, element };
}

/**
 * The "Split at cursor" dialog for a request of the editor page (its Tools menu), which cannot call useSplitMerge()
 * itself since it provides the EditorContext: rendered inside it, it opens the dialog each time request changes.
 *
 * @param {?{path: string, line: number, column: number, nonce?: number}} request a new object for each split
 * @param {?() => void} [onSuggestToc] opens the table of contents tool
 */
export function SplitAtCursor({ request, onSuggestToc }) {
    const { split, element } = useSplitMerge({ onSuggestToc });

    React.useEffect(() => {
        if (request) {
            split(request.path, request.line, request.column);
        }
    }, [request, split]);

    return element;
}

/**
 * The preview of a split or a merge, asked once per opening after the pending tabs are written: {loading} |
 * {preview} | {error, notWellFormed}. reload() asks it again (a page changed since: 409)
 */
function usePreview(request, ask) {
    const { flushAll } = useEditor();
    const [check, setCheck] = React.useState(null);
    const [attempt, setAttempt] = React.useState(0);

    React.useEffect(() => {
        if (!request) {
            setCheck(null);
            return;
        }
        let active = true;
        setCheck({ loading: true });
        // The pending tabs first: the server reads the working copy
        flushAll().catch(() => {}).then(ask(request)).then(
            res => active && setCheck({ preview: res.data }),
            err => active && setCheck({ error: errorText(err, "The preview failed."), notWellFormed: err.response?.data?.not_well_formed ?? [] }),
        );
        return () => {
            active = false;
        };
        // Once per request and reload: ask is made from it
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [request, flushAll, attempt]);

    const reload = React.useCallback(() => setAttempt(value => value + 1), []);
    return [check, setCheck, reload];
}

/**
 * What a refused split or merge shows: the files not well-formed in the dialog, a page changed since the preview
 * (409) a new preview, anything else a message
 */
function failure(err, { preview, setCheck, reload, message, fallback }) {
    if (err.response?.data?.not_well_formed) {
        setCheck({ preview: { ...preview, not_well_formed: err.response.data.not_well_formed } });
    } else if (err.response?.status === 409) {
        message.warning(`${errorText(err, "A page changed since the preview.")} Here is a new preview.`, 8);
        reload();
    } else {
        message.error(errorText(err, fallback), 8);
    }
}

/**
 * Files not well-formed, which refuse the change: a link to each at its line
 */
function NotWellFormed({ files, onClose }) {
    return files.length > 0 && <>
        <Alert type="error" showIcon title={`${files.length} file(s) are not well-formed: fix them first (Tools → Check well-formedness, Mend).`}/>
        <FileRows rows={files.map(item => ({ path: item.path, line: item.line, text: item.message, error: true }))} onClose={onClose}/>
    </>;
}

/**
 * The files whose references change, and those not read
 */
function ReferenceFiles({ preview, onClose, none }) {
    const count = preview.files.reduce((total, item) => total + item.references, 0);
    return <>
        {preview.files.length > 0
            ? <>
                <Text>{count} reference(s) updated in {preview.files.length} file(s):</Text>
                <FileRows rows={preview.files.map(item => ({ path: item.path, text: `${item.references} reference(s)` }))} onClose={onClose}/>
            </>
            : <Text type="secondary">{none}</Text>}
        {preview.skipped?.length > 0 && <Text type="warning">
            <WarningFilled/> Not read (their links are left as they are): {preview.skipped.map(item => item.path).join(", ")}
        </Text>}
    </>;
}

/**
 * "Split at cursor": the page keeps the text before the cursor, the rest goes into a new page right after it
 */
function SplitDialog({ request, onClose, call, onDone }) {
    const { runChange } = useEditor();
    const { message } = App.useApp();
    const [busy, setBusy] = React.useState(false);
    const [check, setCheck, reload] = usePreview(request, ({ path, line, column }) => call("POST", "/split/preview", { path, line, column }));
    const preview = check?.preview;
    const notWellFormed = preview?.not_well_formed ?? check?.notWellFormed ?? [];
    const moved = preview && request && (preview.line !== request.line || preview.column !== request.column);

    const submit = () => {
        setBusy(true);
        runChange(call("POST", "/split", { path: preview.path, etag: preview.etag, line: request.line, column: request.column })).then(data => {
            message.success(`Split: the rest of the page is now ${baseName(data.result.new_path)}`);
            onClose();
            onDone(`${baseName(data.result.path)} was split.`);
        }, err => failure(err, { preview, setCheck, reload, message, fallback: "The page could not be split." })).finally(() => setBusy(false));
    };

    return <Modal
        open={request !== null}
        title={`Split ${baseName(request?.path)} at the cursor`}
        okText="Split"
        okButtonProps={{ disabled: !preview || notWellFormed.length > 0 }}
        confirmLoading={busy}
        onOk={submit}
        onCancel={onClose}
        destroyOnHidden
        width={640}
    >
        <Flex vertical gap={8}>
            {check?.loading && <Spin size="small"/>}
            {check?.error && <Alert type="error" showIcon title={check.error}/>}
            <NotWellFormed files={notWellFormed} onClose={onClose}/>
            {preview && notWellFormed.length === 0 && <>
                <Text>
                    The text before the cursor stays in <Text code>{baseName(preview.path)}</Text>; the rest goes into
                    a new page, <Text code>{preview.new_path}</Text>, right after it in the spine, with the same head.
                </Text>
                {moved && <Text type="secondary">
                    The cursor is inside markup: the cut is at its start, line {preview.line}, column {preview.column}.
                </Text>}
                {preview.reopened.length > 0 && <Text type="secondary">
                    Closed at the cut and opened again in the new page:{" "}
                    {preview.reopened.map((name, index) => <Tag key={index} variant="filled">{`<${name}>`}</Tag>)}
                </Text>}
                <Text type="secondary">{preview.moved_ids} id(s) move to the new page: the links to them follow.</Text>
                <ReferenceFiles preview={preview} onClose={onClose} none="No link needs to change."/>
            </>}
        </Flex>
    </Modal>;
}

/**
 * "Merge…": the pages in spine order, the id each part gets, what the merged pages lose, what the first page gets
 * (namespace declarations), the ids in more than one page (they refuse the merge) and the references that change
 */
function MergeDialog({ request, onClose, call, onDone }) {
    const { runChange } = useEditor();
    const { message } = App.useApp();
    const [busy, setBusy] = React.useState(false);
    const [check, setCheck, reload] = usePreview(request, ({ paths }) => call("POST", "/merge/preview", { paths }));
    const preview = check?.preview;
    const notWellFormed = preview?.not_well_formed ?? check?.notWellFormed ?? [];
    const duplicates = preview?.duplicate_ids ?? [];
    const pages = preview?.pages ?? [];

    const submit = () => {
        setBusy(true);
        runChange(call("POST", "/merge", { files: pages.map(({ path, etag }) => ({ path, etag })) })).then(data => {
            message.success(`${data.result.merged.length} page(s) merged into ${baseName(data.result.path)}`);
            (data.result.warnings ?? []).forEach(warning => message.warning(warning, 8));
            onClose();
            onDone(`Pages were merged into ${baseName(data.result.path)}.`);
        }, err => failure(err, { preview, setCheck, reload, message, fallback: "The pages could not be merged." })).finally(() => setBusy(false));
    };

    return <Modal
        open={request !== null}
        title={`Merge ${request?.paths.length ?? 0} pages`}
        okText="Merge"
        okButtonProps={{ disabled: !preview || notWellFormed.length > 0 || duplicates.length > 0 }}
        confirmLoading={busy}
        onOk={submit}
        onCancel={onClose}
        destroyOnHidden
        width={680}
    >
        <Flex vertical gap={8}>
            {check?.loading && <Spin size="small"/>}
            {check?.error && <Alert type="error" showIcon title={check.error}/>}
            <NotWellFormed files={notWellFormed} onClose={onClose}/>
            {duplicates.length > 0 && <>
                <Alert
                    type="error"
                    showIcon
                    title={`${new Set(duplicates.map(item => item.id)).size} id(s) are in more than one of the pages: their links would become ambiguous. Rename them first.`}
                />
                <FileRows rows={duplicates.map(item => ({ path: item.path, line: item.line, text: `id="${item.id}"`, error: true }))} onClose={onClose}/>
            </>}
            {preview && <>
                <Text>
                    In the order of the spine, the bodies of the other pages go at the end of <Text code>{baseName(preview.path)}</Text>;
                    their heads are dropped, and they leave the manifest and the spine. The links to them (the table of
                    contents, the landmarks and the guide too) go to their part of <Text code>{baseName(preview.path)}</Text>.
                </Text>
                <Table
                    size="small"
                    pagination={false}
                    showHeader={false}
                    rowKey="path"
                    scroll={{ y: 200 }}
                    dataSource={pages}
                    columns={[
                        { key: "index", width: 40, render: (_, page, index) => <Text type="secondary">{index + 1}.</Text> },
                        { key: "path", ellipsis: true, render: (_, page) => <Text title={page.path}>{baseName(page.path)}</Text> },
                        {
                            key: "part",
                            render: (_, page) => page.part_id === null
                                ? <Text type="secondary">receives the others</Text>
                                : <Text type="secondary">
                                    links to it go to <Text code>#{page.part_id}</Text>{page.id_added ? " (id added)" : ""}
                                </Text>,
                        },
                    ]}
                />
                {preview.warnings.length > 0 && <Alert
                    type="warning"
                    showIcon
                    title="What the merged pages lose"
                    description={<ul style={{ margin: 0, paddingInlineStart: 18 }}>
                        {preview.warnings.map((warning, index) => <li key={index}><Text code>{baseName(warning.path)}</Text>: {warning.message}</li>)}
                    </ul>}
                />}
                {preview.notes?.length > 0 && <Alert
                    type="info"
                    showIcon
                    title={`What ${baseName(preview.path)} gets`}
                    description={<ul style={{ margin: 0, paddingInlineStart: 18 }}>
                        {preview.notes.map((note, index) => <li key={index}><Text code>{baseName(note.path)}</Text>: {note.message}</li>)}
                    </ul>}
                />}
                {notWellFormed.length === 0 && <ReferenceFiles preview={preview} onClose={onClose} none="No other file links to the merged pages."/>}
            </>}
        </Flex>
    </Modal>;
}
