import { errorDetail } from "@CoreBundle/api-utils";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { Alert, App, Button, Drawer, Flex, Form, Input, Space } from "antd";
import React from "react";

/** Name of the form, and so its id: the Save button sits in the footer, outside it */
const FORM_NAME = 'manga_edit';

/**
 * A drawer that corrects what the site found by itself, like "Edit shelf" of the books: the path, read-only, and the
 * fields in `children`. When the save fails its reason is above the form, which stays as it was.
 *
 * @param {Object} props
 * @param {string} props.title
 * @param {string} [props.path]
 * @param {boolean} props.open
 * @param {Object} props.initialValues
 * @param {(values: Object) => Promise<{data: Object}>} props.save
 * @param {(data: Object) => void} props.onSaved
 * @param {() => void} props.onClose
 * @param {React.ReactNode} props.children
 */
export default function EditDrawer({ title, path, open, initialValues, save, onSaved, onClose, children }) {
    const [saving, setSaving] = React.useState(false);
    const [error, setError] = React.useState(null);
    const { message } = App.useApp();
    const { isMobile, size, resizable } = useDrawerSize("min(720px, 95vw)");

    const onFinish = values => {
        setSaving(true);
        setError(null);
        save(values)
            .then(({ data }) => {
                message.success('Saved');
                onClose();
                onSaved(data);
            }, err => setError(errorDetail(err)))
            .finally(() => setSaving(false));
    };

    const close = () => {
        if (!saving) {
            setError(null);
            onClose();
        }
    };

    return <Drawer
        open={open}
        title={title}
        placement="right"
        size={size}
        resizable={resizable}
        destroyOnHidden
        onClose={close}
        styles={{ body: { padding: isMobile ? 12 : 24 } }}
        footer={<Flex justify="end">
            <Space>
                <Button disabled={saving} onClick={close}>Cancel</Button>
                <Button type="primary" htmlType="submit" form={FORM_NAME} loading={saving}>Save</Button>
            </Space>
        </Flex>}
    >
        {error && <Alert type="error" showIcon title="It could not be saved" description={error} style={{ marginBottom: 16 }}/>}
        <Form
            layout="vertical"
            name={FORM_NAME}
            clearOnDestroy
            disabled={saving}
            initialValues={initialValues}
            onFinish={onFinish}
            onValuesChange={() => setError(null)}
        >
            {path !== undefined && <Form.Item label="Path" extra="The files are never moved or renamed from here.">
                <Input disabled value={path}/>
            </Form.Item>}
            {children}
        </Form>
    </Drawer>;
}
