import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { errorDetail } from "@CoreBundle/api-utils";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { Alert, App, Button, Drawer, Flex, Form, Input, InputNumber, Space } from "antd";
import React from "react";

/** Name of the form, and so its id: the Save button sits in the footer, outside it */
const FORM_NAME = 'edit_shelf';

/**
 * "Edit shelf": a drawer like "Add shelf" with the name, and the series on RanobeDB the new volumes are looked for in;
 * the folder is shown read-only.
 *
 * When the save fails (a name in use, a series that does not exist), the reason is shown above the form, which stays as
 * it was. The drawer cannot be closed while the request runs.
 *
 * @param {{id: number, name: string, path: string, ranobedb_id: ?number}} shelf
 * @param {boolean} open
 * @param {() => void} onClose
 * @param {(shelf: Object) => void} [onSaved]
 */
export default function ShelfEditDrawer({ shelf, open, onClose, onSaved }) {
    const [saving, setSaving] = React.useState(false);
    const [error, setError] = React.useState(null);
    const [form] = Form.useForm();
    const api = useBackendApi();
    const { message } = App.useApp();
    const { isMobile, size, resizable } = useDrawerSize("min(720px, 95vw)");

    const onFinish = React.useCallback(values => {
        setSaving(true);
        setError(null);
        // The plain api: the reason of a failure is shown here, not in a toast
        api
            .shelves()
            .edit(shelf.id, values.name.trim(), values.ranobedb_id ?? null)
            .then(res => {
                message.success('Shelf updated');
                onClose();
                onSaved?.(res.data);
            }, err => setError(errorDetail(err)))
            .finally(() => setSaving(false));
    }, [api, message, shelf.id, onClose, onSaved]);

    const close = () => {
        if (!saving) {
            setError(null);
            onClose();
        }
    };

    return <Drawer
        open={open}
        title="Edit shelf"
        placement="right"
        size={size}
        resizable={resizable}
        destroyOnHidden
        onClose={close}
        styles={{ body: { padding: isMobile ? 12 : 24 } }}
        footer={
            <Flex justify="end">
                <Space>
                    <Button disabled={saving} onClick={close}>Cancel</Button>
                    <Button type="primary" htmlType="submit" form={FORM_NAME} loading={saving}>Save</Button>
                </Space>
            </Flex>
        }
    >
        {error && <Alert
            type="error"
            showIcon
            title="The shelf could not be saved"
            description={error}
            style={{ marginBottom: 16 }}
        />}
        <Form
            form={form}
            layout="vertical"
            name={FORM_NAME}
            clearOnDestroy
            disabled={saving}
            // The form is mounted at each opening (destroyOnHidden), so these apply every time
            initialValues={{ name: shelf.name, path: shelf.path, ranobedb_id: shelf.ranobedb_id }}
            onFinish={onFinish}
            onValuesChange={() => setError(null)}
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
        </Form>
    </Drawer>;
}
