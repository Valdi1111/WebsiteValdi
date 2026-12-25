import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { useLibraries } from "@BooksBundle/components/libraries/LibrariesContext";
import { libraryPaths, parseId } from "@BooksBundle/components/libraries/libraryPaths";
import { errorDetail } from "@BooksBundle/components/library/add/addBooks";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { CheckOutlined, CloseOutlined, DeleteOutlined, EditOutlined, PlusOutlined } from "@ant-design/icons";
import { Alert, App, AutoComplete, Button, Divider, Drawer, Empty, Flex, Form, Input, Popconfirm, Skeleton, Space, Tag, Tooltip, Typography } from "antd";
import React from "react";
import { matchPath, useLocation, useNavigate } from "react-router";

const { Paragraph, Text, Title } = Typography;

const plural = (count, one, many) => `${count.toLocaleString()} ${count === 1 ? one : many}`;

/**
 * One library of the drawer: its name (renamed in place), its folder, its counts, and Open, Rename and Delete. Delete
 * works only on an empty library, as on the server.
 *
 * @param {import("@BooksBundle/components/libraries/LibrariesContext").LibrarySummary} library
 * @param {boolean} unavailable its folder is not there now
 * @param {boolean} current it is the one of the page
 * @param {() => void} onOpen
 * @param {(name: string) => Promise<void>} onRename
 * @param {() => Promise<void>} onDelete
 */
function LibraryItem({ library, unavailable, current, onOpen, onRename, onDelete }) {
    // The name being typed, null when it is not being renamed
    const [name, setName] = React.useState(null);
    const [saving, setSaving] = React.useState(false);
    const hasContent = library.books_count > 0 || library.shelves_count > 0;

    const save = () => {
        const typed = name.trim();
        if (typed === '' || saving) {
            return;
        }
        if (typed === library.name) {
            setName(null);
            return;
        }
        setSaving(true);
        // When it fails the toast says why, and the typed name stays
        onRename(typed).then(() => setName(null), () => {}).finally(() => setSaving(false));
    };

    return <Flex vertical gap={6} style={{ padding: '12px 0' }}>
        {name === null
            ? <Flex align="center" gap={8} wrap>
                <Text strong style={{ overflowWrap: 'anywhere' }}>{library.name}</Text>
                {current && <Tag color="blue">Shown now</Tag>}
                {unavailable && <Tooltip title="The folder is not there: its disk may not be mounted">
                    <Tag color="error">Folder not found</Tag>
                </Tooltip>}
            </Flex>
            : <Space.Compact style={{ width: '100%' }}>
                <Input
                    autoFocus
                    value={name}
                    maxLength={255}
                    disabled={saving}
                    status={name.trim() === '' ? 'error' : undefined}
                    aria-label="Library name"
                    onChange={event => setName(event.target.value)}
                    onPressEnter={save}
                    onKeyDown={event => {
                        if (event.key === 'Escape') {
                            // Not the drawer
                            event.stopPropagation();
                            setName(null);
                        }
                    }}
                />
                <Button type="primary" icon={<CheckOutlined/>} loading={saving} disabled={name.trim() === ''} onClick={save} aria-label="Save the name"/>
                <Button icon={<CloseOutlined/>} disabled={saving} onClick={() => setName(null)} aria-label="Keep the old name"/>
            </Space.Compact>}
        <Text type="secondary" style={{ fontSize: 12, overflowWrap: 'anywhere' }}>{library.base_path}</Text>
        <Flex align="center" justify="space-between" gap={8} wrap>
            <Text type="secondary" style={{ fontSize: 12 }}>
                {plural(library.books_count, 'book', 'books')}, {plural(library.shelves_count, 'shelf', 'shelves')}
            </Text>
            <Space size={4}>
                {!current && <Button size="small" onClick={onOpen}>Open</Button>}
                <Button size="small" icon={<EditOutlined/>} disabled={name !== null} onClick={() => setName(library.name)}>Rename</Button>
                <Tooltip title={hasContent ? 'Only a library without books and shelves can be deleted' : null}>
                    <Popconfirm
                        title={`Delete "${library.name}"?`}
                        description="Its folder and its files stay as they are."
                        okText="Delete"
                        okButtonProps={{ danger: true }}
                        // The toast says why it failed
                        onConfirm={() => onDelete().catch(() => {})}
                    >
                        <Button size="small" danger icon={<DeleteOutlined/>} disabled={hasContent}>Delete</Button>
                    </Popconfirm>
                </Tooltip>
            </Space>
        </Flex>
    </Flex>;
}

/**
 * The form of a new library: a name and a folder of the server, picked among the ones the server offers (the first
 * level of the allowed folders) or typed, for a deeper one. The name follows the folder until it is typed by hand.
 *
 * @param {{roots: string[], ignored_roots: string[], folders: string[]}} overview
 * @param {(name: string, folder: string) => Promise<void>} onAdd
 */
function AddLibrary({ overview, onAdd }) {
    const [form] = Form.useForm();
    const [adding, setAdding] = React.useState(false);
    const [error, setError] = React.useState(null);
    const nameEdited = React.useRef(false);

    const ignored = overview.ignored_roots.length > 0 && <Alert
        type="warning"
        showIcon
        style={{ marginBottom: 16 }}
        title={<>Not used from <Text code>BOOKS_LIBRARY_ROOTS</Text>: {overview.ignored_roots.join(', ')}</>}
        description={'Only absolute paths count, and not "/", which would open the whole server.'}
    />;

    if (overview.roots.length === 0) {
        return <>
            {ignored}
            <Alert
                type="info"
                showIcon
                title="Adding libraries is switched off"
                description={<>
                    <Paragraph>
                        A library gives its admins the files of its folder, so the server decides which folders can
                        become one. To switch it on, write the folders that hold your libraries, separated by commas,
                        in <Text code>.env.local</Text> on the server:
                    </Paragraph>
                    <Text code>BOOKS_LIBRARY_ROOTS="/some/path,/another/path"</Text>
                </>}
            />
        </>;
    }

    const onValuesChange = changed => {
        setError(null);
        if ('name' in changed) {
            nameEdited.current = changed.name !== '';
        }
        if ('folder' in changed && !nameEdited.current) {
            form.setFieldValue('name', (changed.folder ?? '').split('/').filter(Boolean).at(-1) ?? '');
        }
    };

    const onFinish = values => {
        setAdding(true);
        setError(null);
        onAdd(values.name.trim(), values.folder.trim()).then(() => {
            form.resetFields();
            nameEdited.current = false;
        }, err => setError(errorDetail(err))).finally(() => setAdding(false));
    };

    return <>
        {ignored}
        {error && <Alert
            type="error"
            showIcon
            title="The library could not be added"
            description={error}
            style={{ marginBottom: 16 }}
        />}
        <Form form={form} layout="vertical" name="add_library" disabled={adding} onValuesChange={onValuesChange} onFinish={onFinish}>
            <Form.Item
                label="Folder"
                name="folder"
                extra={<>A folder that already exists below {overview.roots.join(', ')}. It cannot be changed later.</>}
                rules={[{ required: true, whitespace: true, message: 'Choose the folder of the library.' }]}
            >
                <AutoComplete
                    options={overview.folders.map(folder => ({ value: folder }))}
                    showSearch={{ filterOption: (typed, option) => option.value.toLowerCase().includes(typed.toLowerCase()) }}
                    placeholder={`${overview.roots[0]}/…`}
                    maxLength={255}
                />
            </Form.Item>
            <Form.Item
                label="Name"
                name="name"
                rules={[{ required: true, whitespace: true, message: 'Enter the library name.' }]}
            >
                <Input placeholder="Library name" maxLength={255}/>
            </Form.Item>
            <Button type="primary" htmlType="submit" icon={<PlusOutlined/>} loading={adding}>Add library</Button>
        </Form>
    </>;
}

/**
 * "Manage libraries" (books admins, from the avatar menu and the library selector): a drawer with the libraries, to
 * open, rename or delete, and the form of a new one. It reads GET /api/libraries/manage at each opening and after each
 * change. Files are never touched, only the table of the libraries.
 *
 * @param {boolean} open
 * @param {() => void} onClose
 */
export default function ManageLibrariesDrawer({ open, onClose }) {
    const api = useBackendApi();
    const { reload } = useLibraries();
    const { message } = App.useApp();
    const navigate = useNavigate();
    const { pathname } = useLocation();
    const { isMobile, size, resizable } = useDrawerSize("min(560px, 95vw)");
    const [overview, setOverview] = React.useState(null);
    const [error, setError] = React.useState(null);

    // The drawer is outside the routes of a library
    const currentId = parseId(matchPath('/libraries/:libraryId/*', pathname)?.params.libraryId);

    const load = React.useCallback(() => {
        setError(null);
        return api.libraries().manage().then(res => setOverview(res.data), err => setError(errorDetail(err)));
    }, [api]);

    React.useEffect(() => {
        if (open) {
            load();
        }
    }, [open, load]);

    const toast = (loadingContent, successContent) => api.withLoadingMessage({ key: 'library-manage', loadingContent, successContent }).libraries();

    const add = (name, folder) => api.libraries().add(name, folder).then(() => {
        message.success('Library added');
        return Promise.all([load(), reload()]);
    });
    const rename = (id, name) => toast('Renaming library...', 'Library renamed').rename(id, name)
        .then(() => Promise.all([load(), reload()]));
    const remove = id => toast('Deleting library...', 'Library deleted').delete(id)
        .then(() => Promise.all([load(), reload()]))
        // The page of a library that is gone: to another one, or to the page without libraries
        .then(() => id === currentId && navigate('/'));

    let body;
    if (overview === null) {
        body = error === null
            ? <Skeleton active/>
            : <Alert
                type="error"
                showIcon
                title="The libraries could not be loaded"
                description={error}
                action={<Button size="small" onClick={load}>Retry</Button>}
            />;
    } else {
        body = <>
            {error !== null && <Alert type="warning" showIcon title="The list could not be refreshed" description={error}/>}
            {overview.libraries.length === 0
                ? <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="There are no libraries yet"/>
                : overview.libraries.map((library, index) => <React.Fragment key={library.id}>
                    {index > 0 && <Divider style={{ margin: 0 }}/>}
                    <LibraryItem
                        library={library}
                        unavailable={overview.unavailable.includes(library.id)}
                        current={library.id === currentId}
                        onOpen={() => {
                            onClose();
                            navigate(libraryPaths(library.id).all);
                        }}
                        onRename={name => rename(library.id, name)}
                        onDelete={() => remove(library.id)}
                    />
                </React.Fragment>)}
            <Divider/>
            <Title level={5}>Add a library</Title>
            <AddLibrary overview={overview} onAdd={add}/>
        </>;
    }

    return <Drawer
        open={open}
        title="Manage libraries"
        placement="right"
        size={size}
        resizable={resizable}
        destroyOnHidden
        onClose={onClose}
        styles={{ body: { padding: isMobile ? 12 : 24 } }}
    >
        {body}
    </Drawer>;
}
