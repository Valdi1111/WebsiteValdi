import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { Form, Input, InputNumber, Modal } from "antd";
import React from "react";

/**
 * "Edit shelf": the name, and the series on RanobeDB the new volumes are looked for in; the folder is shown read-only.
 *
 * @param {{id: number, name: string, path: string, ranobedb_id: ?number}|null} shelf
 * @param {boolean} open
 * @param {() => void} onClose
 * @param {(shelf: Object) => void} [onSaved]
 */
export default function ShelfEditModal({ shelf, open, onClose, onSaved }) {
    const [confirmLoading, setConfirmLoading] = React.useState(false);
    const [form] = Form.useForm();
    const api = useBackendApi();

    const onFinish = React.useCallback(data => {
        if (!shelf) {
            return;
        }
        setConfirmLoading(true);
        api
            .withLoadingMessage({
                key: 'shelf-edit-loader',
                loadingContent: 'Updating shelf...',
                successContent: 'Shelf updated',
            })
            .shelves()
            .edit(shelf.id, data.name.trim(), data.ranobedb_id ?? null)
            .then(res => {
                onClose();
                onSaved?.(res.data);
            }, () => {})
            .finally(() => setConfirmLoading(false));
    }, [api, shelf, onClose, onSaved]);

    return <Modal
        open={open}
        title="Edit shelf"
        onCancel={onClose}
        destroyOnHidden
        okText="Save"
        okButtonProps={{ htmlType: 'submit' }}
        confirmLoading={confirmLoading}
        modalRender={dom =>
            <Form
                form={form}
                layout="vertical"
                name="edit_shelf_modal"
                clearOnDestroy
                // The form is mounted at each opening (destroyOnHidden)
                initialValues={{ name: shelf?.name, path: shelf?.path, ranobedb_id: shelf?.ranobedb_id }}
                onFinish={onFinish}
            >
                {dom}
            </Form>
        }
    >
        <Form.Item label="Folder" name="path" extra="The folder of a shelf cannot change.">
            <Input disabled/>
        </Form.Item>
        <Form.Item
            label="Name"
            name="name"
            rules={[{ required: true, whitespace: true, message: 'Enter the shelf name.' }]}
        >
            <Input placeholder="Shelf name" maxLength={255}/>
        </Form.Item>
        <Form.Item
            label="RanobeDB series"
            name="ranobedb_id"
            extra={<>The number in the address of the series on <a href="https://ranobedb.org/series" target="_blank" rel="noreferrer">ranobedb.org</a>, for the new volumes. Empty: found by the shelf name.</>}
        >
            <InputNumber min={1} precision={0} controls={false} placeholder="2405" style={{ width: '100%' }}/>
        </Form.Item>
    </Modal>;
}
