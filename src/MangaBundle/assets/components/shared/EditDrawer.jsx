import { errorDetail } from "@CoreBundle/api-utils";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { withLock } from "@MangaBundle/utils/metadata";
import { Alert, App, Button, Drawer, Flex, Form, Input, Skeleton, Space } from "antd";
import React from "react";

/** Name of the form, and so its id: the Save button sits in the footer, outside it */
const FORM_NAME = 'manga_edit';

/**
 * The form, new at each opening. It keeps the values it started with, `opened`, also when the page gets newer ones.
 */
function OpenedForm({ initialValues, onFinish, ...props }) {
    const [opened] = React.useState(initialValues);
    return <Form layout="vertical" name={FORM_NAME} clearOnDestroy initialValues={opened} onFinish={values => onFinish(values, opened)} {...props}/>;
}

/**
 * A drawer with a form, like "Edit shelf" of the books: the path, read-only, and the fields in `children`. When the save
 * fails its reason is above the form, which stays as it was.
 *
 * The locks of the fields are the value `locked` of the form: changing one of the `lockable` fields locks it, and
 * LockableItem shows its lock.
 *
 * @param {Object} props
 * @param {string} props.title
 * @param {string} [props.path]
 * @param {boolean} props.open
 * @param {Object} props.initialValues
 * @param {() => Promise<Object>} [props.load] asked at each opening, for the initial values the page does not have
 * @param {string[]} [props.lockable]
 * @param {(values: Object, opened: Object) => Promise<{data: Object}>} props.save `opened`: the values the form started
 *        with
 * @param {boolean} [props.busy] nothing can be saved now
 * @param {(data: Object) => void} props.onSaved
 * @param {() => void} props.onClose
 * @param {string} [props.okText]
 * @param {string} [props.doneText]
 * @param {React.ReactNode} props.children
 */
export default function EditDrawer({
    title, path, open, initialValues, load, lockable = [], save, busy = false, onSaved, onClose, okText = 'Save', doneText = 'Saved', children,
}) {
    const [form] = Form.useForm();
    const [saving, setSaving] = React.useState(false);
    // {title, detail}
    const [error, setError] = React.useState(null);
    const [loaded, setLoaded] = React.useState(null);
    const { message } = App.useApp();
    const { size, resizable } = useDrawerSize("min(720px, 95vw)");
    const waiting = Boolean(load) && loaded === null;

    const latestLoad = React.useRef(load);
    latestLoad.current = load;
    React.useEffect(() => {
        if (!open || !latestLoad.current) {
            return undefined;
        }
        let active = true;
        setLoaded(null);
        latestLoad.current().then(
            values => active && setLoaded(values),
            err => active && setError({ title: 'It could not be loaded', detail: errorDetail(err) }),
        );
        return () => {
            active = false;
        };
    }, [open]);

    const onFinish = (values, opened) => {
        setSaving(true);
        setError(null);
        save(values, opened)
            .then(({ data }) => {
                message.success(doneText);
                onClose();
                onSaved(data);
            }, err => setError({ title: 'It could not be saved', detail: errorDetail(err) }))
            .finally(() => setSaving(false));
    };

    const onValuesChange = changed => {
        setError(null);
        const fields = lockable.filter(field => field in changed);
        if (fields.length > 0) {
            form.setFieldValue('locked', withLock(form.getFieldValue('locked'), fields, true));
        }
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
        footer={<Flex justify="end">
            <Space>
                <Button disabled={saving} onClick={close}>Cancel</Button>
                <Button type="primary" htmlType="submit" form={FORM_NAME} loading={saving} disabled={waiting || busy}>{okText}</Button>
            </Space>
        </Flex>}
    >
        {error && <Alert type="error" showIcon title={error.title} description={error.detail} style={{ marginBottom: 16 }}/>}
        {waiting ? !error && <Skeleton active paragraph={{ rows: 6 }}/> : <OpenedForm
            form={form}
            disabled={saving}
            initialValues={{ ...initialValues, ...loaded }}
            onFinish={onFinish}
            onValuesChange={onValuesChange}
        >
            {path !== undefined && <Form.Item label="Path" extra="The files are never moved or renamed from here.">
                <Input disabled value={path}/>
            </Form.Item>}
            {children}
        </OpenedForm>}
    </Drawer>;
}
