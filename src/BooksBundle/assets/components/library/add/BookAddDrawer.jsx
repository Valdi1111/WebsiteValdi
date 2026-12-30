import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { compareNames, isInFolder, normalizeFolder, prepareFiles } from "@BooksBundle/components/library/add/bookAddFiles";
import BookAddViews from "@BooksBundle/components/library/add/BookAddViews";
import BookUpload from "@BooksBundle/components/library/add/BookUpload";
import useStartOperation from "@BooksBundle/components/library/useStartOperation";
import { errorDetail } from "@CoreBundle/api-utils";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { PlusOutlined } from "@ant-design/icons";
import { Alert, Button, Drawer, Empty, Flex, Skeleton, Space, Typography } from "antd";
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
 * "Add books": a drawer on the right (720px on a desktop, resizable from its edge; the whole width on phones) with
 * the EPUB files of the library that are not registered or queued yet (GET …/find-new), to choose the ones to
 * register. Two views share the selection and the search (BookAddViews): "Folders", the folder tree, and "Recent", the
 * files newest first grouped by day. Opened from a folder (a shelf page), both views show only that folder until its
 * tag is closed.
 *
 * "Add" sends the paths of the selected files in one request (POST …/books) and closes the drawer: the worker reads
 * and registers them, and the panel in the header says how far it is and which files could not be added. The drawer
 * stays open only when the request is refused, as when the folder of the library is not there.
 *
 * New files can be uploaded into a folder of the library first (BookUpload): the list is then read again, with the
 * uploaded files selected, in the "Recent" view, where they come first. It is read again also when every upload failed:
 * a file whose answer was lost is in the library.
 *
 * The list loads again at each opening, and everything but the chosen view starts afresh.
 *
 * @param {boolean} open
 * @param {?string} folder the library folder the drawer was opened from (e.g. "/Overlord", no trailing slash), to
 *        show only the files at or below it; null for the whole library
 * @param {() => void} onClose closes the drawer (Cancel, the close button, Escape, the mask while nothing is
 *        being uploaded, or the books queued)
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
    const [uploading, setUploading] = React.useState(false);
    // The folder the views are restricted to: not any more once files were uploaded somewhere else
    const [scope, setScope] = React.useState(folder);

    const api = useBackendApi();
    const start = useStartOperation();
    // 720px until the edge is dragged; the dragged width is kept while the page stays open
    const { size, resizable } = useDrawerSize("min(720px, 95vw)");

    // Each opening starts afresh, from the render that opens the drawer (no frame with the previous list)
    const [openShown, setOpenShown] = React.useState(open);
    if (open !== openShown) {
        setOpenShown(open);
        if (open) {
            setFiles(null);
            setError(null);
            setSelected(new Set());
            setAdding(false);
            setUploading(false);
            setScope(folder);
        }
    }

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

    const add = () => {
        // In natural path order, so that the volumes of a series are registered in order
        const paths = (files ?? [])
            .filter(file => selected.has(file.path))
            .map(file => file.path)
            .sort(compareNames);
        setAdding(true);
        start(client => client.books().add(paths)).then(started => {
            setAdding(false);
            if (started) {
                onClose();
            }
        });
    };

    const listError = error && <Alert type="error" showIcon title="The new files could not be listed" description={error} style={noShrink}/>;
    let body;
    if (error && !files?.length) {
        body = listError;
    } else if (files === null) {
        body = <Skeleton active paragraph={{ rows: 8 }}/>;
    } else if (files.length === 0) {
        body = <Empty description="Every EPUB file of the library is already registered or queued"/>;
    } else {
        body = <>
            {listError}
            <BookAddViews
                files={files}
                folder={scope}
                view={view}
                onViewChange={setView}
                selected={selected}
                onSelectedChange={setSelected}
            />
        </>;
    }

    const amount = selected.size;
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
            body: { display: "flex", flexDirection: "column", gap: 12, overflow: "hidden" },
        }}
        footer={
            <Flex align="center" justify="space-between" wrap gap={8}>
                <Flex align="center" gap={4}>
                    <Text>{amount} selected</Text>
                    {amount > 0 && <Button type="link" size="small" onClick={() => setSelected(new Set())}>Clear</Button>}
                </Flex>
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
