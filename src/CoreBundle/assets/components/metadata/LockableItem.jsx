import { withLock } from "@CoreBundle/components/metadata/metadata";
import { LockFilled, UnlockOutlined } from "@ant-design/icons";
import { Button, Flex, Form, Tooltip } from "antd";
import React from "react";

const NoInput = () => null;

/** The place of the locks in a form (EditDrawer): one for each form that has LockableItem */
export const LocksItem = () => <Form.Item name="locked" noStyle><NoInput/></Form.Item>;

/**
 * Locks the fields that the user changes, for `onEdit` of EditDrawer: the locks are the value `locked` of the form
 *
 * @param {string[]} lockable
 * @returns {(changed: Object, form: Object) => void}
 */
export const lockEdited = lockable => (changed, form) => {
    const fields = lockable.filter(field => field in changed);
    if (fields.length > 0) {
        form.setFieldValue('locked', withLock(form.getFieldValue('locked'), fields, true));
    }
};

function LockButton({ field, label }) {
    const form = Form.useFormInstance();
    const locked = Form.useWatch('locked', form)?.includes(field) ?? false;
    const name = `${locked ? 'Unlock' : 'Lock'}: ${label}`;

    return <Tooltip title={locked ? 'Locked: a refresh of the metadata keeps it. Click to unlock it' : 'A refresh of the metadata can change it. Click to lock it'}>
        <Button
            type="text"
            size="small"
            icon={locked ? <LockFilled/> : <UnlockOutlined/>}
            onClick={() => form.setFieldValue('locked', withLock(form.getFieldValue('locked'), [field], !locked))}
            aria-label={name}
            aria-pressed={locked}
        />
    </Tooltip>;
}

/**
 * A field that a refresh of the metadata can change, with its lock next to the label
 *
 * @param {Object} props the ones of Form.Item
 * @param {string} props.name also the name of its lock
 * @param {string} props.label
 */
export default function LockableItem({ name, label, ...props }) {
    return <Form.Item name={name} label={<Flex align="center" gap={4}>{label}<LockButton field={name} label={label}/></Flex>} {...props}/>;
}
