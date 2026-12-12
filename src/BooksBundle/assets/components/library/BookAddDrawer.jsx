import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { CaretRightOutlined, PlusOutlined } from "@ant-design/icons";
import { Alert, App, Button, Checkbox, Collapse, Drawer, Empty, Flex, Form, Grid, Skeleton, Space, Typography } from "antd";
import React from "react";

const { Text } = Typography;
const { useBreakpoint } = Grid;

/**
 * Paths of the checked files, from the form values ({path: checked})
 * @param {Object<string, boolean>} values
 * @returns {string[]}
 */
function selectedPaths(values) {
    return Object.entries(values ?? {})
        .filter(([, checked]) => checked)
        .map(([path]) => path);
}

/**
 * "Add book", from the avatar menu: a drawer on the right (the whole width on phones) with the EPUB files of the
 * library that are not registered yet (GET …/find-new), one collapsible panel per first-level folder and a checkbox
 * per file. "Add" sends POST …/books {url} for every checked file at once; the server reads each file, the browser
 * downloads nothing.
 *
 * The list loads again at each opening. After an error the backend's message is shown as a toast, the books added
 * before it stay added, and the drawer keeps its list and selection; closing it clears them.
 *
 * @param {boolean} open
 * @param {(open: boolean) => void} setOpen
 */
export default function BookAddDrawer({ open, setOpen }) {
    // {folder: [{path, file}]} once loaded, null while loading
    const [groups, setGroups] = React.useState(null);
    const [error, setError] = React.useState(null);
    const [adding, setAdding] = React.useState(false);
    const [selectedAmount, setSelectedAmount] = React.useState(0);

    const [form] = Form.useForm();
    const { message } = App.useApp();
    const api = useBackendApi();
    const screens = useBreakpoint();
    const isMobile = !screens.sm;
    // Width dragged by the user (pixels), kept while the page stays open; null until the first resize. The size prop
    // wins over the drawer's own dragged width, so the drag has to come back through it
    const [width, setWidth] = React.useState(null);

    React.useEffect(() => {
        if (!open) {
            return;
        }
        let active = true;
        setGroups(null);
        setError(null);
        setSelectedAmount(0);
        api
            .books()
            .findNew()
            .then(res => {
                if (active) {
                    setGroups(res.data);
                }
            })
            .catch(err => {
                if (active) {
                    setError(err.response?.data?.detail ?? err.message ?? 'The request failed.');
                }
            });
        return () => {
            active = false;
        };
    }, [api, open]);

    const close = React.useCallback(() => setOpen(false), [setOpen]);

    const onValuesChange = React.useCallback((changed, values) => {
        setSelectedAmount(selectedPaths(values).length);
    }, []);

    const onFinish = React.useCallback(values => {
        const paths = selectedPaths(values);
        if (paths.length === 0) {
            return;
        }
        message.open({
            key: 'books-add-loader',
            type: 'loading',
            content: 'Adding books...',
            duration: 0,
        });
        setAdding(true);
        Promise
            .all(paths.map(path => api.withErrorHandling().books().create(path)))
            .then(
                () => {
                    message.open({
                        key: 'books-add-loader',
                        type: 'success',
                        content: 'Books added successfully',
                        duration: 2.5,
                    });
                    setAdding(false);
                    setOpen(false);
                },
                err => {
                    message.destroy('books-add-loader');
                    // The error toast comes from withErrorHandling; the books added before the error stay added
                    setAdding(false);
                    console.error(err);
                }
            );
    }, [api, message, setOpen]);

    const items = React.useMemo(() => Object.entries(groups ?? {}).map(([folder, files]) => ({
        key: folder,
        label: folder,
        extra: <Text type="secondary">{files.length}</Text>,
        children: <Flex vertical>
            {files.map(book =>
                <Form.Item key={book.path} name={book.path} valuePropName="checked" initialValue={false} noStyle>
                    <Checkbox>{book.file}</Checkbox>
                </Form.Item>
            )}
        </Flex>,
    })), [groups]);

    let body;
    if (error) {
        body = <Alert type="error" showIcon title="The new files could not be listed" description={error}/>;
    } else if (groups === null) {
        body = <Skeleton active paragraph={{ rows: 8 }}/>;
    } else if (items.length === 0) {
        body = <Empty description="Every EPUB file of the library is already registered"/>;
    } else {
        // Cleared when unmounted (the drawer closed, or the list loading again): the next opening starts unchecked
        body = <Form form={form} name="add_books" clearOnDestroy onValuesChange={onValuesChange} onFinish={onFinish}>
            <Collapse
                expandIcon={({ isActive }) => <CaretRightOutlined rotate={isActive ? 90 : 0}/>}
                items={items}
                bordered={false}
                accordion
            />
        </Form>;
    }

    return <Drawer
        open={open}
        title="Add books to Library"
        placement="right"
        size={isMobile ? "100%" : `min(${width ?? 720}px, 95vw)`}
        resizable={isMobile ? false : { onResize: setWidth }}
        destroyOnHidden
        onClose={close}
        footer={
            <Flex align="center" justify="space-between" wrap gap={8}>
                <span>{selectedAmount} items selected</span>
                <Space>
                    <Button onClick={close}>Cancel</Button>
                    <Button
                        type="primary"
                        icon={<PlusOutlined/>}
                        loading={adding}
                        disabled={selectedAmount === 0}
                        onClick={() => form.submit()}
                    >
                        Add
                    </Button>
                </Space>
            </Flex>
        }
    >
        {body}
    </Drawer>;
}
