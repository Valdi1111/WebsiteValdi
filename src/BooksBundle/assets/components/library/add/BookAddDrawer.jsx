import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { compareNames, isInFolder, normalizeFolder, prepareFiles } from "@BooksBundle/components/library/add/bookAddFiles";
import BookAddViews from "@BooksBundle/components/library/add/BookAddViews";
import BookUpload from "@BooksBundle/components/library/add/BookUpload";
import { BOOK_REQUESTS_AT_ONCE } from "@BooksBundle/constants";
import { errorDetail, settlePool } from "@CoreBundle/api-utils";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { PlusOutlined } from "@ant-design/icons";
import { Alert, App, Button, Drawer, Empty, Flex, Skeleton, Space, Typography } from "antd";
import React from "react";

const { Text } = Typography;

const noShrink = { flex: "none" };

/**
 * "{n} book(s)"
 *
 * @param {number} amount
 * @returns {string}
 */
function books(amount) {
    return amount === 1 ? "1 book" : `${amount} books`;
}

/**
 * The files that could not be added, each with the reason the server gave; closable
 *
 * @param {{path: string, detail: string}[]} failures
 * @param {() => void} onClose
 */
function FailuresAlert({ failures, onClose }) {
    return <Alert
        type="error"
        showIcon
        closable={{ onClose }}
        style={noShrink}
        title={`${books(failures.length)} could not be added`}
        description={
            // Its own scroll: the trees below keep the height left
            <ul style={{ margin: 0, paddingInlineStart: 20, maxHeight: 160, overflowY: "auto" }}>
                {failures.map(({ path, detail }) =>
                    <li key={path}><Text strong style={{ wordBreak: "break-word" }}>{path}</Text>: {detail}</li>
                )}
            </ul>
        }
    />;
}

/**
 * "Add books": a drawer on the right (720px on a desktop, resizable from its edge; the whole width on phones) with
 * the EPUB files of the library that are not registered yet (GET …/find-new), to choose the ones to register. Two
 * views share the selection and the search (BookAddViews): "Folders", the folder tree, and "Recent", the files
 * newest first grouped by day. Opened from a folder (a shelf page), both views show only that folder until its tag is
 * closed.
 *
 * "Add" sends POST …/books {url} for every selected file, three at a time (each request reads an EPUB on the server
 * and publishes a Mercure update); the browser downloads nothing. The footer shows the progress. The added files
 * leave the list and the selection. When every file was added the drawer closes; otherwise it stays open with the
 * files that failed still selected, and an alert lists them with the reason the server gave.
 *
 * New files can be uploaded into a folder of the library first (BookUpload): the list is then read again, with the
 * uploaded files selected, in the "Recent" view, where they come first. It is read again also when every upload failed:
 * a file whose answer was lost is in the library.
 *
 * The list loads again at each opening, and everything but the chosen view starts afresh. The drawer can be closed
 * while books are being added: the requests already sent finish, no new one starts, and their outcome is ignored.
 *
 * @param {boolean} open
 * @param {?string} folder the library folder the drawer was opened from (e.g. "/Overlord", no trailing slash), to
 *        show only the files at or below it; null for the whole library
 * @param {() => void} onClose closes the drawer (Cancel, the close button, Escape, the mask while nothing is
 *        being uploaded, or every book added)
 */
export default function BookAddDrawer({ open, folder = null, onClose }) {
    // The unregistered files once loaded (null while loading)
    const [files, setFiles] = React.useState(null);
    const [error, setError] = React.useState(null);
    // Paths of the selected files
    const [selected, setSelected] = React.useState(() => new Set());
    // Kept from one opening to the next while the page stays open
    const [view, setView] = React.useState("folders");
    const [adding, setAdding] = React.useState(false);
    // {done, total} while adding
    const [progress, setProgress] = React.useState(null);
    // [{path, detail}] of the last "Add" when some files failed
    const [failures, setFailures] = React.useState(null);
    const [uploading, setUploading] = React.useState(false);
    // The folder the views are restricted to: not any more once files were uploaded somewhere else
    const [scope, setScope] = React.useState(folder);

    const api = useBackendApi();
    const { message } = App.useApp();
    // 720px until the edge is dragged; the dragged width is kept while the page stays open
    const { isMobile, size, resizable } = useDrawerSize("min(720px, 95vw)");

    // Each opening starts afresh, from the render that opens the drawer (no frame with the previous list)
    const [openShown, setOpenShown] = React.useState(open);
    if (open !== openShown) {
        setOpenShown(open);
        if (open) {
            setFiles(null);
            setError(null);
            setSelected(new Set());
            setAdding(false);
            setProgress(null);
            setFailures(null);
            setUploading(false);
            setScope(folder);
        }
    }

    // Changes at each opening and closing (and on unmount): an "Add" of another opening drops its outcome
    const sessionRef = React.useRef(0);
    React.useEffect(() => {
        sessionRef.current += 1;
        return () => {
            sessionRef.current += 1;
        };
    }, [open]);

    // Only the answer of the last request counts
    const requestRef = React.useRef(0);
    const load = React.useCallback((uploaded = []) => {
        const request = ++requestRef.current;
        api
            .books()
            .findNew()
            .then(res => {
                if (request === requestRef.current) {
                    const list = prepareFiles(res.data?.files);
                    setFiles(list);
                    setError(null);
                    setSelected(previous => new Set([...previous, ...list.map(file => file.path).filter(path => uploaded.includes(path))]));
                }
            })
            .catch(err => {
                if (request === requestRef.current) {
                    setError(errorDetail(err));
                }
            });
    }, [api]);

    React.useEffect(() => {
        if (!open) {
            return undefined;
        }
        load();
        return () => {
            requestRef.current += 1;
        };
    }, [open, load]);

    const onUploaded = React.useCallback((paths, target) => {
        if (paths.length > 0) {
            const restriction = normalizeFolder(scope);
            if (restriction !== null && !isInFolder(target, restriction)) {
                setScope(null);
            }
            setView("recent");
        }
        load(paths);
    }, [scope, load]);

    const clearSelection = React.useCallback(() => setSelected(new Set()), []);
    const closeFailures = React.useCallback(() => setFailures(null), []);

    const add = React.useCallback(async () => {
        // In natural path order, so the volumes of a series are registered in order (three at a time)
        const paths = (files ?? [])
            .filter(file => selected.has(file.path))
            .map(file => file.path)
            .sort(compareNames);
        if (paths.length === 0) {
            return;
        }
        const session = sessionRef.current;
        const isCurrent = () => sessionRef.current === session;

        setAdding(true);
        setFailures(null);
        setProgress({ done: 0, total: paths.length });

        // The plain api: every outcome is collected and shown here, not one toast per error
        const results = await settlePool(paths, BOOK_REQUESTS_AT_ONCE, path => api.books().create(path), {
            shouldContinue: isCurrent,
            onSettled: () => {
                if (isCurrent()) {
                    setProgress(previous => previous && { ...previous, done: previous.done + 1 });
                }
            },
        });
        if (!isCurrent()) {
            // Closed meanwhile: the next opening loads the list again
            return;
        }

        const added = new Set();
        const failed = [];
        results.forEach((result, index) => {
            if (result?.status === "fulfilled") {
                added.add(paths[index]);
            } else {
                failed.push({ path: paths[index], detail: errorDetail(result?.reason) });
            }
        });

        setAdding(false);
        setProgress(null);
        setFiles(previous => previous?.filter(file => !added.has(file.path)) ?? previous);
        // The files that failed stay selected
        setSelected(previous => new Set([...previous].filter(path => !added.has(path))));

        if (failed.length === 0) {
            message.success(`${books(added.size)} added`);
            onClose();
            return;
        }
        setFailures(failed);
        message.warning(paths.length === 1
            ? "The book could not be added"
            : `${failed.length} of ${paths.length} books could not be added`);
    }, [api, files, selected, message, onClose]);

    const listError = error && <Alert type="error" showIcon title="The new files could not be listed" description={error} style={noShrink}/>;
    let body;
    if (error && !files?.length) {
        body = listError;
    } else if (files === null) {
        body = <Skeleton active paragraph={{ rows: 8 }}/>;
    } else if (files.length === 0) {
        body = <Empty description="Every EPUB file of the library is already registered"/>;
    } else {
        body = <>
            {listError}
            {failures && <FailuresAlert failures={failures} onClose={closeFailures}/>}
            <BookAddViews
                files={files}
                folder={scope}
                view={view}
                onViewChange={setView}
                selected={selected}
                onSelectedChange={setSelected}
                disabled={adding}
            />
        </>;
    }

    const amount = selected.size;
    const status = adding && progress
        ? <Text>Adding {progress.done} / {progress.total}…</Text>
        : <Flex align="center" gap={4}>
            <Text>{amount} selected</Text>
            {amount > 0 && <Button type="link" size="small" onClick={clearSelection}>Clear</Button>}
        </Flex>;

    return <Drawer
        open={open}
        title="Add books to Library"
        placement="right"
        size={size}
        resizable={resizable}
        destroyOnHidden
        onClose={onClose}
        // Closing it stops the uploads: a large file takes a while, and a click beside the drawer is easily done
        mask={{ closable: !uploading }}
        styles={{
            // A column: the trees take the height left (they are virtual and need a height in pixels)
            body: { display: "flex", flexDirection: "column", gap: 12, overflow: "hidden", padding: isMobile ? 12 : 24 },
        }}
        footer={
            <Flex align="center" justify="space-between" wrap gap={8}>
                {status}
                <Space style={{ marginInlineStart: "auto" }}>
                    <Button onClick={onClose}>Cancel</Button>
                    <Button
                        type="primary"
                        icon={<PlusOutlined/>}
                        loading={adding}
                        disabled={amount === 0 || uploading}
                        onClick={add}
                    >
                        Add {books(amount)}
                    </Button>
                </Space>
            </Flex>
        }
    >
        <BookUpload folder={folder} disabled={adding} uploading={uploading} onUploadingChange={setUploading} onUploaded={onUploaded}/>
        {body}
    </Drawer>;
}
