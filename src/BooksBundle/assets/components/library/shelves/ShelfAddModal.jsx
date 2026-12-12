import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import FileManagerTreeSelect from "@CoreBundle/components/file-manager/FileManagerTreeSelect";
import { FolderOpenOutlined } from "@ant-design/icons";
import { Form, Input, Modal } from "antd";
import React from "react";

/**
 * Last segment of a folder path ("/Light novels/Overlord" → "Overlord")
 * @param {?string} path
 * @returns {string}
 */
function folderName(path) {
    return (path ?? '').split('/').filter(Boolean).pop() ?? '';
}

/**
 * "Add shelf": a folder of the library (picked from its folder tree) and a name, which follows the folder's name until
 * it is edited. POST …/shelves attaches every book below the folder.
 *
 * @param {boolean} open
 * @param {() => void} onClose
 * @param {?string} [initialPath] a folder to start from ("Create shelf" on a folder of "Not in shelves")
 * @param {(shelf: {id: number, name: string, path: string}) => void} [onAdded]
 */
export default function ShelfAddModal({ open, onClose, initialPath = null, onAdded }) {
    const [confirmLoading, setConfirmLoading] = React.useState(false);
    const [form] = Form.useForm();
    // Whether the name was typed by hand: then a new folder no longer replaces it
    const nameEdited = React.useRef(false);
    const api = useBackendApi();

    React.useEffect(() => {
        if (open) {
            nameEdited.current = false;
        }
    }, [open]);

    const onFinish = React.useCallback(data => {
        setConfirmLoading(true);
        api
            .withLoadingMessage({
                key: 'shelf-add-loader',
                loadingContent: 'Adding shelf...',
                successContent: 'Shelf added',
            })
            .shelves()
            .add(data.path, data.name.trim())
            .then(res => {
                onClose();
                onAdded?.(res.data);
            }, () => {})
            .finally(() => setConfirmLoading(false));
    }, [api, onClose, onAdded]);

    return <Modal
        open={open}
        title="Add shelf"
        onCancel={onClose}
        destroyOnHidden
        okText="Add"
        okButtonProps={{ htmlType: 'submit' }}
        confirmLoading={confirmLoading}
        modalRender={dom =>
            <Form
                form={form}
                layout="vertical"
                name="add_shelf_modal"
                clearOnDestroy
                // The form is mounted at each opening (destroyOnHidden), so these apply every time
                initialValues={{ path: initialPath ?? undefined, name: folderName(initialPath) }}
                onFinish={onFinish}
                onValuesChange={changed => {
                    if ('name' in changed) {
                        nameEdited.current = true;
                    }
                    if ('path' in changed && !nameEdited.current) {
                        form.setFieldValue('name', folderName(changed.path));
                    }
                }}
            >
                {dom}
            </Form>
        }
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
            rules={[{ required: true, whitespace: true, message: 'Enter the shelf name.' }]}
        >
            <Input placeholder="Shelf name" maxLength={255}/>
        </Form.Item>
    </Modal>;
}
