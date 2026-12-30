import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import ShelfPreview from "@BooksBundle/components/library/shelves/ShelfPreview";
import { errorDetail } from "@CoreBundle/api-utils";
import { useRefreshActivities } from "@CoreBundle/components/activity/ActivityProvider";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import FileManagerTreeSelect from "@CoreBundle/components/file-manager/FileManagerTreeSelect";
import { FolderOpenOutlined, PlusOutlined } from "@ant-design/icons";
import { Alert, App, Button, Drawer, Empty, Flex, Form, Input, Skeleton, Space, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/** Name of the form, and so its id: the Add button sits in the footer, outside it */
const FORM_NAME = 'add_shelf';

/**
 * "Add shelf": a drawer on the right (720px on a desktop, resizable from its edge; the whole width on phones) with a
 * folder of the library (picked from its folder tree), a name, and the books that will join the shelf.
 *
 * Choosing a folder loads GET …/shelves/preview: the list of the books (ShelfPreview) and the suggested name, which
 * fills the field until the name is typed by hand. The server checks the folder there as it does for the creation, so
 * a folder that cannot become a shelf says why before anything is sent. Only the answer for the folder shown counts.
 *
 * "Add shelf" waits for the preview, then sends POST …/shelves, which attaches the same books. When it fails, the
 * reason is shown above the form, which stays as it was. The drawer cannot be closed while the request runs.
 *
 * @param {boolean} open
 * @param {() => void} onClose
 * @param {?string} [initialPath] a folder to start from ("Create shelf" on a folder of "Not in shelves")
 * @param {(shelf: {id: number, name: string, path: string}) => void} [onAdded]
 */
export default function ShelfAddDrawer({ open, onClose, initialPath = null, onAdded }) {
    const [path, setPath] = React.useState(initialPath);
    // {path, preview, error}: the last answer, with the folder it was asked for
    const [answer, setAnswer] = React.useState(null);
    // Changes to ask for the preview of the same folder again
    const [attempt, setAttempt] = React.useState(0);
    const [adding, setAdding] = React.useState(false);
    const [addError, setAddError] = React.useState(null);
    // Whether the name was typed by hand: then a new folder no longer replaces it
    const nameEdited = React.useRef(false);
    const addErrorRef = React.useRef(null);

    const [form] = Form.useForm();
    const api = useBackendApi();
    const { message } = App.useApp();
    const refreshActivities = useRefreshActivities();
    // 720px until the edge is dragged; the dragged width is kept while the page stays open
    const { size, resizable } = useDrawerSize("min(720px, 95vw)");

    // Each opening starts afresh, from the render that opens the drawer (no frame with the previous preview)
    const [openShown, setOpenShown] = React.useState(open);
    if (open !== openShown) {
        setOpenShown(open);
        if (open) {
            setPath(initialPath);
            setAnswer(null);
            setAddError(null);
        }
    }

    React.useEffect(() => {
        if (open) {
            nameEdited.current = false;
        }
    }, [open]);

    React.useEffect(() => {
        if (!open || !path) {
            return undefined;
        }
        // A late answer for another folder is dropped
        let active = true;
        api
            .shelves()
            .preview(path)
            .then(res => {
                if (active) {
                    setAnswer({ path, preview: res.data, error: null });
                }
            })
            .catch(err => {
                if (active) {
                    setAnswer({ path, preview: null, error: errorDetail(err) });
                }
            });
        return () => {
            active = false;
        };
    }, [api, open, path, attempt]);

    const current = path && answer?.path === path ? answer : null;
    const preview = current?.preview ?? null;
    // The suggested name when another shelf has it: refused here, before the server does
    const takenName = preview && !preview.name_available ? preview.name : null;

    React.useEffect(() => {
        if (!preview) {
            return;
        }
        if (!nameEdited.current) {
            form.setFieldValue('name', preview.name);
        }
        // Shows that the name is taken, or takes that error away when it was about the folder before
        if (form.getFieldValue('name')) {
            form.validateFields(['name']).catch(() => {});
        }
    }, [form, preview]);

    const onValuesChange = React.useCallback(changed => {
        setAddError(null);
        if ('name' in changed) {
            nameEdited.current = true;
        }
        if ('path' in changed) {
            setPath(changed.path ?? null);
            setAnswer(null);
            if (!nameEdited.current) {
                form.setFieldValue('name', '');
            }
        }
    }, [form]);

    // The button is in the footer, always on screen, while the list of books scrolls the top of the drawer away: the
    // reason of a refused shelf has to come into view
    React.useEffect(() => {
        if (addError) {
            addErrorRef.current?.scrollIntoView({ block: 'nearest' });
        }
    }, [addError]);

    const onFinish = React.useCallback(values => {
        setAdding(true);
        setAddError(null);
        // The plain api: the reason of a failure is shown here, not in a toast
        api
            .shelves()
            .add(values.path, values.name.trim())
            .then(res => {
                message.success('Shelf added');
                // The worker looks for its series
                refreshActivities();
                onClose();
                onAdded?.(res.data);
            }, err => setAddError(errorDetail(err)))
            .finally(() => setAdding(false));
    }, [api, message, refreshActivities, onClose, onAdded]);

    const close = () => {
        if (!adding) {
            onClose();
        }
    };

    let body;
    let status = null;
    if (!path) {
        body = <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Choose a folder to see the books that will join the shelf"/>;
    } else if (!current) {
        body = <Skeleton active paragraph={{ rows: 6 }}/>;
    } else if (current.error) {
        body = <Alert
            type="error"
            showIcon
            title="This folder cannot be previewed"
            description={current.error}
            action={<Button size="small" onClick={() => {
                setAnswer(null);
                setAttempt(previous => previous + 1);
            }}>Retry</Button>}
        />;
    } else {
        body = <ShelfPreview preview={preview}/>;
        status = preview.books.length === 1 ? '1 book will join' : `${preview.books.length} books will join`;
    }

    return <Drawer
        open={open}
        title="Add shelf"
        placement="right"
        size={size}
        resizable={resizable}
        destroyOnHidden
        onClose={close}
        footer={
            <Flex align="center" justify="space-between" wrap gap={8}>
                <Text>{status}</Text>
                <Space style={{ marginInlineStart: 'auto' }}>
                    <Button disabled={adding} onClick={close}>Cancel</Button>
                    <Button
                        type="primary"
                        htmlType="submit"
                        form={FORM_NAME}
                        icon={<PlusOutlined/>}
                        loading={adding}
                        disabled={!preview}
                    >
                        Add shelf
                    </Button>
                </Space>
            </Flex>
        }
    >
        {addError && <div ref={addErrorRef} style={{ marginBottom: 16 }}>
            <Alert type="error" showIcon title="The shelf could not be added" description={addError}/>
        </div>}
        <Form
            form={form}
            layout="vertical"
            name={FORM_NAME}
            clearOnDestroy
            disabled={adding}
            scrollToFirstError
            // The form is mounted at each opening (destroyOnHidden), so these apply every time
            initialValues={{ path: initialPath ?? undefined, name: '' }}
            onFinish={onFinish}
            onValuesChange={onValuesChange}
        >
            <Form.Item
                label="Folder"
                name="path"
                extra="A folder at the root of the library. Every book below it joins the shelf, and so do the books added to it later."
                rules={[{ required: true, message: 'Choose the folder of the shelf.' }]}
            >
                <FileManagerTreeSelect
                    apiUrl={api.fmUrl()}
                    prefix={<FolderOpenOutlined/>}
                    placeholder="Folder"
                    showSearch
                    treeLine
                    showAddButton={false}
                    // Only the folders at the root: new books join the shelf of their first-level folder
                    depth={0}
                    style={{ width: '100%' }}
                    styles={{ popup: { root: { maxHeight: 400, overflow: 'auto' } } }}
                />
            </Form.Item>
            <Form.Item
                label="Name"
                name="name"
                rules={[
                    { required: true, whitespace: true, message: 'Enter the shelf name.' },
                    {
                        validator: (_, value) => takenName !== null && value?.trim() === takenName
                            ? Promise.reject(new Error('Another shelf already has this name.'))
                            : Promise.resolve(),
                    },
                ]}
            >
                <Input placeholder="Shelf name" maxLength={255}/>
            </Form.Item>
        </Form>
        {body}
    </Drawer>;
}
