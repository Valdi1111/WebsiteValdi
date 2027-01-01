import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { useEditor } from "@BooksBundle/components/editor/EditorContext";
import NameList from "@CoreBundle/components/selection/NameList";
import { formatBytes } from "@CoreBundle/format-utils";
import { CloseCircleFilled, CloudUploadOutlined, DeleteOutlined, WarningFilled } from "@ant-design/icons";
import { Alert, App, Button, Flex, Input, Modal, Spin, Table, Typography, Upload, theme } from "antd";
import React from "react";

const { Text } = Typography;

/** Files sent in one upload at most: PHP's max_file_uploads (BookFileOperations::MAX_UPLOAD_FILES on the server) */
const MAX_UPLOAD_FILES = 20;

/** Largest file added at once (BookFileOperations::MAX_FILE_BYTES) */
const MAX_FILE_BYTES = 64 * 1024 * 1024;

/**
 * Largest upload, all files together: under PHP's post_max_size (260 MB on the servers), beyond which the request
 * arrives empty
 */
const MAX_UPLOAD_BYTES = 250 * 1024 * 1024;

/**
 * The group of the Book Browser a new file goes into, from its extension, as the server decides it
 * (EpubTreeBuilder::groupOfName()): its default folder is the state's default_folders[group]
 */
const GROUP_OF_EXTENSION = {
    xhtml: "text", html: "text", htm: "text",
    css: "styles",
    jpg: "images", jpeg: "images", png: "images", gif: "images", webp: "images", svg: "images",
    ttf: "fonts", otf: "fonts", woff: "fonts", woff2: "fonts",
    mp3: "audio", m4a: "audio", ogg: "audio",
    mp4: "video", webm: "video",
};

/**
 * Where a new file goes by default: the folder where the book keeps files of its kind ("OEBPS/Images/a.png")
 */
export function defaultPath(state, fileName) {
    const extension = fileName.split(".").pop().toLowerCase();
    const folder = state.default_folders?.[GROUP_OF_EXTENSION[extension] ?? "misc"] ?? "";
    return folder ? `${folder}/${fileName}` : fileName;
}

/**
 * A free name for a new page, as Sigil names them: Section0001.xhtml, Section0002.xhtml...
 */
function newPagePath(state) {
    const taken = new Set(state.files.map(file => file.path.toLowerCase()));
    for (let number = 1; ; number++) {
        const path = defaultPath(state, `Section${String(number).padStart(4, "0")}.xhtml`);
        if (!taken.has(path.toLowerCase())) {
            return path;
        }
    }
}

/**
 * The spine as the state gives it: every file with a spine index (pages of the Text group, and SVG pages), in
 * reading order
 */
export function spineOf(files) {
    return files.filter(file => file.spine_index !== null && file.spine_index !== undefined)
        .sort((a, b) => a.spine_index - b.spine_index);
}

/**
 * Why a file cannot be deleted (the server refuses it too), or null: the files of the container, the package
 * document, the navigation document of an EPUB 3, the NCX of an EPUB 2
 */
export function cannotDelete(state, file) {
    if (file.path === "mimetype" || file.path === "META-INF/container.xml" || file.path === "META-INF/encryption.xml" || file.path === state.opf_path) {
        return "A file of the container itself";
    }
    if (file.nav) {
        return "The navigation document, which an EPUB 3 book must have";
    }
    if (!String(state.version ?? "").startsWith("3") && file.media_type === "application/x-dtbncx+xml") {
        return "The table of contents (NCX) of this EPUB 2 book";
    }
    return null;
}

/**
 * Whether a file keeps its name: mimetype, the files of META-INF, the package document
 */
export function cannotRename(state, file) {
    return file.path === "mimetype" || file.path.startsWith("META-INF/") || file.path === state.opf_path;
}

/**
 * The message of a failed request: the server's {detail}, else the error's own
 */
export function errorText(err, fallback) {
    return err?.response?.data?.detail ?? err?.message ?? fallback;
}

/**
 * The file operations of the Book Browser (README §6.10): the requests, and their dialogs.
 *
 * Every change goes through runChange() of the editor page: the pending tabs are written first, then the page moves
 * the tabs of renamed files, closes those of deleted files, reloads the changed ones and takes the new state.
 *
 * @param {?string} selected the path of the file shown (new pages go after it in the spine)
 * @param {(file: Object) => void} onOpen opens a file in a tab (a new page, once added)
 * @returns {{
 *   actions: {
 *     addFiles: () => void, newPage: () => void, rename: (file: Object) => void, remove: (paths: string[]) => void,
 *     setSpine: (spine: Array<{path: string, linear: boolean}>) => Promise<void>, setCover: (path: string) => Promise<void>,
 *   },
 *   element: React.ReactNode,
 * }} actions stay the same object from one render to the next; element holds the dialogs
 */
export function useFileOperations({ selected, onOpen }) {
    const api = useBackendApi();
    const { bookId, state, runChange } = useEditor();
    const { message } = App.useApp();
    // The dialog open: {action: "add"|"page"|"rename"|"delete", file?, paths?}
    const [dialog, setDialog] = React.useState(null);
    const close = React.useCallback(() => setDialog(null), []);

    const request = React.useCallback(
        (method, path, data) => () => api.editor().request(bookId, method, path, data),
        [api, bookId],
    );

    // The page after which new pages go: the file shown, when it is in the spine
    const after = state.files.find(file => file.path === selected && file.spine_index !== null)?.path ?? null;

    const setSpine = React.useCallback(spine => runChange(request("PUT", "/spine", { spine }))
        .then(() => {}, err => message.error(errorText(err, "The spine could not be changed."))), [runChange, request, message]);

    const setCover = React.useCallback(path => runChange(request("PUT", "/cover", { path }))
        .then(() => message.success("Cover set"), err => message.error(errorText(err, "The cover could not be set."))), [runChange, request, message]);

    const element = <>
        <AddFilesDialog open={dialog?.action === "add"} onClose={close} after={after} request={request}/>
        <NewPageDialog open={dialog?.action === "page"} onClose={close} after={after} request={request} onOpen={onOpen}/>
        <RenameDialog file={dialog?.action === "rename" ? dialog.file : null} onClose={close} request={request}/>
        <DeleteDialog paths={dialog?.action === "delete" ? dialog.paths : null} onClose={close} request={request}/>
    </>;

    const actions = React.useMemo(() => ({
        addFiles: () => setDialog({ action: "add" }),
        newPage: () => setDialog({ action: "page" }),
        rename: file => setDialog({ action: "rename", file }),
        remove: paths => setDialog({ action: "delete", paths }),
        setSpine,
        setCover,
    }), [setSpine, setCover]);

    return { actions, element };
}

/**
 * "Add files…": files chosen or dropped, each with the path it takes in the book (the folder of its kind by
 * default, editable), sent in one upload
 */
function AddFilesDialog({ open, onClose, after, request }) {
    const { state, runChange } = useEditor();
    const { message } = App.useApp();
    // [{uid, file, path}]
    const [files, setFiles] = React.useState([]);
    const [busy, setBusy] = React.useState(false);
    // How many files and bytes are chosen, also between the calls of beforeUpload for the files of one drop
    const countRef = React.useRef({ files: 0, bytes: 0 });
    countRef.current = { files: files.length, bytes: files.reduce((total, item) => total + item.file.size, 0) };

    const add = file => {
        if (countRef.current.files >= MAX_UPLOAD_FILES) {
            message.warning(`At most ${MAX_UPLOAD_FILES} files at once.`);
        } else if (file.size > MAX_FILE_BYTES) {
            message.warning(`"${file.name}" is too large (${formatBytes(MAX_FILE_BYTES)} at most).`);
        } else if (countRef.current.bytes + file.size > MAX_UPLOAD_BYTES) {
            message.warning(`At most ${formatBytes(MAX_UPLOAD_BYTES)} at once: add "${file.name}" in another upload.`);
        } else {
            countRef.current = { files: countRef.current.files + 1, bytes: countRef.current.bytes + file.size };
            setFiles(current => [...current, { uid: file.uid, file, path: defaultPath(state, file.name) }]);
        }
        // Kept here, sent with the others by "Add"
        return false;
    };

    const submit = () => {
        const form = new FormData();
        files.forEach(({ file, path }) => {
            form.append("files[]", file, file.name);
            form.append("paths[]", path.trim());
        });
        if (after) {
            form.append("after", after);
        }
        setBusy(true);
        runChange(request("POST", "/add", form)).then(data => {
            message.success(`${data.result.added.length} file(s) added`);
            onClose();
        }, err => message.error(errorText(err, "The files could not be added."), 8)).finally(() => setBusy(false));
    };

    return <Modal
        open={open}
        title="Add files"
        okText={files.length > 0 ? `Add ${files.length} file(s)` : "Add"}
        okButtonProps={{ disabled: files.length === 0 || files.some(({ path }) => path.trim() === "") }}
        confirmLoading={busy}
        onOk={submit}
        onCancel={onClose}
        afterClose={() => setFiles([])}
        destroyOnHidden
        width={640}
    >
        <Flex vertical gap={12}>
            <Upload.Dragger multiple showUploadList={false} beforeUpload={add} fileList={[]}>
                <p className="ant-upload-drag-icon"><CloudUploadOutlined/></p>
                <p className="ant-upload-text">Click or drag files here</p>
                <p className="ant-upload-hint">Pages (.xhtml), style sheets, images, fonts, audio, video: at most {MAX_UPLOAD_FILES} files and {formatBytes(MAX_UPLOAD_BYTES)} at once, {formatBytes(MAX_FILE_BYTES)} each.</p>
            </Upload.Dragger>
            {files.map(({ uid, file, path }) => <Flex key={uid} gap={8} align="center">
                <Input
                    value={path}
                    onChange={event => setFiles(current => current.map(item => item.uid === uid ? { ...item, path: event.target.value } : item))}
                    suffix={<Text type="secondary">{formatBytes(file.size)}</Text>}
                    aria-label={`Path of ${file.name} in the book`}
                />
                <Button type="text" icon={<DeleteOutlined/>} aria-label="Leave it out" onClick={() => setFiles(current => current.filter(item => item.uid !== uid))}/>
            </Flex>)}
            {files.length > 0 && <Text type="secondary">
                Each file gets a manifest item; the pages also go into the spine, {after ? <>after <Text code>{after.split("/").pop()}</Text></> : "at the end"}.
            </Text>}
        </Flex>
    </Modal>;
}

/**
 * "New XHTML file": a minimal page of the book's version, at the path given, after the page shown in the spine
 */
function NewPageDialog({ open, onClose, after, request, onOpen }) {
    const { state, runChange } = useEditor();
    const { message } = App.useApp();
    const [path, setPath] = React.useState("");
    const [busy, setBusy] = React.useState(false);

    React.useEffect(() => {
        if (open) {
            setPath(newPagePath(state));
        }
        // Only when it opens: the state changes as the user types elsewhere
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const submit = () => {
        setBusy(true);
        runChange(request("POST", "/add/xhtml", { path: path.trim(), after })).then(data => {
            const file = data.state?.files.find(item => item.path === data.result.added[0]);
            if (file) {
                onOpen(file);
            }
            onClose();
        }, err => message.error(errorText(err, "The page could not be added."), 8)).finally(() => setBusy(false));
    };

    return <Modal open={open} title="New XHTML file" okText="Add" okButtonProps={{ disabled: path.trim() === "" }} confirmLoading={busy} onOk={submit} onCancel={onClose} destroyOnHidden>
        <Flex vertical gap={8}>
            <Input value={path} onChange={event => setPath(event.target.value)} onPressEnter={() => !busy && path.trim() !== "" && submit()} autoFocus aria-label="Path of the new page"/>
            <Text type="secondary">
                An empty page {String(state.version ?? "").startsWith("3") ? "(EPUB 3, HTML5)" : "(EPUB 2, XHTML 1.1)"} in the manifest and the spine, {after ? <>after <Text code>{after.split("/").pop()}</Text></> : "at the end"}.
            </Text>
        </Flex>
    </Modal>;
}

/**
 * Files to show in a dialog, each a link that opens it at its line (the dialog closes); also used by the split and
 * merge dialogs (SplitMerge.jsx)
 *
 * @param {Array<{path: string, line?: ?number, text: React.ReactNode, error?: boolean}>} rows
 */
export function FileRows({ rows, onClose }) {
    const { openAt } = useEditor();
    const { token } = theme.useToken();
    // A key of each row's own: two references on one line share path and line. antd deprecates the index
    // parameter of a rowKey function
    const keyed = rows.map((row, index) => ({ ...row, key: `${row.path}:${row.line}:${index}` }));
    return <Table
        size="small"
        pagination={false}
        showHeader={false}
        scroll={{ y: 240 }}
        rowKey="key"
        dataSource={keyed}
        columns={[
            {
                key: "file",
                ellipsis: true,
                render: (_, row) => <Button type="link" size="small" style={{ padding: 0 }} onClick={() => {
                    onClose();
                    openAt(row.path, { line: row.line ?? 1 });
                }}>
                    {row.error && <CloseCircleFilled style={{ color: token.colorError }}/>} {row.path}{row.line ? `:${row.line}` : ""}
                </Button>,
            },
            { key: "text", render: (_, row) => <Text type="secondary">{row.text}</Text> },
        ]}
    />;
}

/**
 * "Rename / Move…": the new path (folder and name), and as it is typed what changes: the files whose references
 * are updated, and those that are not well-formed (the rename waits for them to be fixed)
 */
function RenameDialog({ file, onClose, request }) {
    const { flushAll, runChange } = useEditor();
    const { message } = App.useApp();
    const [path, setPath] = React.useState("");
    // The last dry run and the path it was made for: {path, preview} | {path, error}
    const [check, setCheck] = React.useState(null);
    const [busy, setBusy] = React.useState(false);
    // The pending tabs, written once per opening: the dry run reads the working copy
    const flushedRef = React.useRef(Promise.resolve());

    React.useEffect(() => {
        setPath(file?.path ?? "");
        setCheck(null);
        if (file) {
            flushedRef.current = flushAll().catch(() => {});
        }
    }, [file, flushAll]);

    const target = path.trim();
    const unchanged = !file || target === "" || target === file.path;

    // The dry run, 0.4 s after the typing stops. The state only changes when its answer comes: a state set in the
    // effect itself, at every key, adds a render to each one, and fast typing then goes past React's limit of
    // nested updates (the page went blank)
    React.useEffect(() => {
        if (unchanged) {
            return;
        }
        let active = true;
        const timer = setTimeout(() => {
            flushedRef.current.then(request("POST", "/rename/preview", { renames: [{ from: file.path, to: target }] })).then(
                res => active && setCheck({ path: target, preview: res.data }),
                err => active && setCheck({ path: target, error: errorText(err, "The new name cannot be checked.") }),
            );
        }, 400);
        return () => {
            active = false;
            clearTimeout(timer);
        };
    }, [file, target, unchanged, request]);

    // The dry run of the path typed now; none yet while it runs
    const current = !unchanged && check?.path === target ? check : null;
    const loading = !unchanged && current === null;
    const preview = current?.preview;
    const notWellFormed = preview?.not_well_formed ?? [];

    const submit = () => {
        setBusy(true);
        runChange(request("POST", "/rename", { renames: [{ from: file.path, to: target }] })).then(data => {
            const count = data.result.files.length;
            message.success(count > 0 ? `Renamed; references updated in ${count} file(s)` : "Renamed");
            onClose();
        }, err => {
            if (err.response?.data?.not_well_formed) {
                setCheck({ path: target, preview: { ...(preview ?? { files: [], skipped: [] }), not_well_formed: err.response.data.not_well_formed } });
            } else {
                message.error(errorText(err, "The file could not be renamed."), 8);
            }
        }).finally(() => setBusy(false));
    };

    return <Modal
        open={file !== null}
        title={`Rename or move ${file?.path.split("/").pop() ?? ""}`}
        okText="Rename"
        okButtonProps={{ disabled: !preview || notWellFormed.length > 0 }}
        confirmLoading={busy}
        onOk={submit}
        onCancel={onClose}
        destroyOnHidden
        width={640}
    >
        <Flex vertical gap={8}>
            <Input
                value={path}
                onChange={event => setPath(event.target.value)}
                onPressEnter={() => !busy && preview && notWellFormed.length === 0 && submit()}
                status={current?.error ? "error" : undefined}
                autoFocus
                aria-label="New path in the book"
            />
            <Text type="secondary">The full path in the book: change the folder to move the file. Its links, and the links to it, are updated.</Text>
            {loading && <Spin size="small"/>}
            {current?.error && <Text type="danger">{current.error}</Text>}
            {notWellFormed.length > 0 && <>
                <Alert type="error" showIcon title={`${notWellFormed.length} file(s) to update are not well-formed: fix them first (Tools → Check well-formedness, Mend).`}/>
                <FileRows rows={notWellFormed.map(item => ({ path: item.path, line: item.line, text: item.message, error: true }))} onClose={onClose}/>
            </>}
            {preview && notWellFormed.length === 0 && (preview.files.length > 0
                ? <>
                    <Text>References updated in {preview.files.length} file(s):</Text>
                    <FileRows rows={preview.files.map(item => ({ path: item.path, text: `${item.references} reference(s)` }))} onClose={onClose}/>
                </>
                : <Text>No other file refers to it.</Text>)}
            {preview?.skipped?.length > 0 && <Text type="warning">
                <WarningFilled/> Not read (their links are left as they are): {preview.skipped.map(item => item.path).join(", ")}
            </Text>}
        </Flex>
    </Modal>;
}

/**
 * "Delete…": the files, and the references the other files still have to them (links, images, style sheets, the
 * table of contents), which the delete leaves as they are
 */
function DeleteDialog({ paths, onClose, request }) {
    const { flushAll, runChange } = useEditor();
    const { message } = App.useApp();
    // {loading} | {preview} | {error}
    const [check, setCheck] = React.useState(null);
    const [busy, setBusy] = React.useState(false);

    React.useEffect(() => {
        if (!paths) {
            setCheck(null);
            return;
        }
        let active = true;
        setCheck({ loading: true });
        // The pending tabs first: the references are read in the working copy
        flushAll().catch(() => {}).then(request("POST", "/delete/preview", { paths })).then(
            res => active && setCheck({ preview: res.data }),
            err => active && setCheck({ error: errorText(err, "The files cannot be deleted.") }),
        );
        return () => {
            active = false;
        };
    }, [paths, request, flushAll]);

    const preview = check?.preview;
    const references = preview?.references ?? [];

    const submit = () => {
        setBusy(true);
        runChange(request("POST", "/delete", { paths })).then(data => {
            message.success(`${data.result.deleted.length} file(s) deleted`);
            (data.result.warnings ?? []).forEach(warning => message.warning(warning, 8));
            onClose();
        }, err => message.error(errorText(err, "The files could not be deleted."), 8)).finally(() => setBusy(false));
    };

    return <Modal
        open={paths !== null}
        title={paths?.length === 1 ? `Delete ${paths[0].split("/").pop()}?` : `Delete ${paths?.length ?? 0} files?`}
        okText={references.length > 0 ? "Delete anyway" : "Delete"}
        okButtonProps={{ danger: true, disabled: !preview }}
        confirmLoading={busy}
        onOk={submit}
        onCancel={onClose}
        destroyOnHidden
        width={640}
    >
        <Flex vertical gap={8}>
            {check?.loading && <Spin size="small"/>}
            {check?.error && <Alert type="error" showIcon title={check.error}/>}
            {preview && <>
                {preview.files.length > 1 && <NameList items={preview.files} nameOf={file => <Text code>{file}</Text>} keyOf={file => file}/>}
                <Text>
                    {preview.files.length === 1 ? <Text code>{preview.files[0]}</Text> : `${preview.files.length} files`} leave
                    the book: the manifest, the spine, the guide, the landmarks and the cover no longer name {preview.files.length === 1 ? "it" : "them"}.
                </Text>
                {references.length > 0
                    ? <>
                        <Alert type="warning" showIcon title={`${references.length} reference(s) in other files will point to nothing: they are not changed.`}/>
                        <FileRows rows={references.map(item => ({ path: item.path, line: item.line, text: item.href }))} onClose={onClose}/>
                    </>
                    : <Text type="secondary">No other file refers to {preview.files.length === 1 ? "it" : "them"}.</Text>}
                {preview.skipped?.length > 0 && <Text type="warning">
                    <WarningFilled/> Not read: {preview.skipped.map(item => item.path).join(", ")}
                </Text>}
            </>}
        </Flex>
    </Modal>;
}
