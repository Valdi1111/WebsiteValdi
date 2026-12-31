import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import { tagsChange, tagsOf } from "@CoreBundle/components/file-manager/tags/fileTags";
import TagSelect from "@CoreBundle/components/file-manager/tags/TagSelect";
import { Flex, Tag, Typography } from "antd";
import React from "react";

/**
 * The tags of a file or a folder with their names. Who may write adds and removes them here: each change is saved at once.
 *
 * @param {import("@CoreBundle/components/file-manager/files/useFileActions").FileEntry} entry
 */
export default function EntryTagsField({ entry }) {
    const { tags, changeTags, readOnly } = useFileManager();
    const own = tagsOf(tags, entry.tags);
    // The names in the field while a change is being saved
    const [saving, setSaving] = React.useState(null);
    const lastSave = React.useRef(0);

    if (readOnly) {
        return own.length === 0
            ? <Typography.Text type="secondary">No tags</Typography.Text>
            : <Flex wrap gap={4}>
                {own.map(({ id, name, color }) => <Tag key={id} color={color} style={{ marginInlineEnd: 0 }}>{name}</Tag>)}
            </Flex>;
    }

    const save = names => {
        const save = ++lastSave.current;
        setSaving(names);
        changeTags([entry], tagsChange(own, names)).catch(() => {}).finally(() => {
            if (save === lastSave.current) {
                setSaving(null);
            }
        });
    };

    return <TagSelect
        value={saving ?? own.map(({ name }) => name)}
        onChange={save}
        loading={saving !== null}
        placeholder="Add tags"
        aria-label={`Tags of ${entry.title}`}
    />;
}
