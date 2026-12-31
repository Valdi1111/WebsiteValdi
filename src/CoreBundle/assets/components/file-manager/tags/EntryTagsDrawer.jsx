import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import { describeEntries } from "@CoreBundle/components/file-manager/files/useFileActions";
import EntryTagsField from "@CoreBundle/components/file-manager/tags/EntryTagsField";
import { tagsInUse } from "@CoreBundle/components/file-manager/tags/fileTags";
import TagSelect from "@CoreBundle/components/file-manager/tags/TagSelect";
import { App, Button, Drawer, Flex, Form, Typography } from "antd";
import React from "react";

const FORM_NAME = "file_tags";

/**
 * The tags to add to several entries and the ones to take off them, saved together.
 */
function ManyEntriesForm({ entries, onSave }) {
    const { tags } = useFileManager();
    const inUse = tagsInUse(tags, entries).map(tag => ({ ...tag, note: `on ${tag.on} of ${entries.length}` }));

    return <Form
        name={FORM_NAME}
        layout="vertical"
        initialValues={{ add: [], remove: [] }}
        onFinish={({ add, remove }) => onSave({ add, remove: inUse.filter(tag => remove.includes(tag.name)).map(({ id }) => id) })}
    >
        <Form.Item label="Add" name="add">
            <TagSelect placeholder="Tags for all of them"/>
        </Form.Item>
        <Form.Item label="Remove" name="remove">
            <TagSelect
                mode="multiple"
                options={inUse}
                disabled={inUse.length === 0}
                placeholder={inUse.length === 0 ? "None of them has a tag" : "Tags to take off them"}
            />
        </Form.Item>
    </Form>;
}

/**
 * The tags of the entries chosen in a menu or in the selection. For one entry each change is saved at once, as in the
 * preview, which a folder does not have on a phone.
 *
 * @param {?import("@CoreBundle/components/file-manager/files/useFileActions").FileEntry[]} entries null when it is closed
 * @param {() => void} onClose
 */
export default function EntryTagsDrawer({ entries, onClose }) {
    const { changeTags } = useFileManager();
    const { message } = App.useApp();
    const { size, resizable } = useDrawerSize("min(420px, 95vw)");
    const [saving, setSaving] = React.useState(false);
    // What it shows while it closes
    const latest = React.useRef([]);
    if (entries !== null) {
        latest.current = entries;
    }
    const shown = latest.current;
    const isOne = shown.length === 1;

    const save = change => {
        if (change.add.length + change.remove.length === 0) {
            onClose();
            return;
        }
        setSaving(true);
        changeTags(shown, change).then(() => {
            message.success(`Tags of ${describeEntries(shown)} changed`);
            onClose();
        }, () => {}).finally(() => setSaving(false));
    };

    return <Drawer
        open={entries !== null}
        title={isOne ? "Tags" : `Tags of ${describeEntries(shown)}`}
        placement="right"
        size={size}
        resizable={resizable}
        destroyOnHidden
        onClose={onClose}
        footer={!isOne && <Flex justify="end" gap={8}>
            <Button disabled={saving} onClick={onClose}>Cancel</Button>
            <Button type="primary" htmlType="submit" form={FORM_NAME} loading={saving}>Save</Button>
        </Flex>}
    >
        {isOne
            ? <Flex vertical gap={12}>
                <Typography.Text strong style={{ overflowWrap: "anywhere" }}>{shown[0].title}</Typography.Text>
                <EntryTagsField entry={shown[0]}/>
            </Flex>
            : <ManyEntriesForm entries={shown} onSave={save}/>}
    </Drawer>;
}
