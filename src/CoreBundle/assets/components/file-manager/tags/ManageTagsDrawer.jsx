import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import { MAX_TAG_LENGTH, TAG_COLORS } from "@CoreBundle/components/file-manager/tags/fileTags";
import TagDot from "@CoreBundle/components/file-manager/tags/TagDot";
import { formatCount } from "@CoreBundle/format-utils";
import { CheckOutlined, DeleteOutlined } from "@ant-design/icons";
import { Button, Drawer, Dropdown, Empty, Flex, Popconfirm, Typography } from "antd";
import React from "react";

/**
 * A tag: a click on its color or on the pencil of its name changes it, one on its count shows the files that have it.
 */
function TagRow({ tag, onEdit, onDelete, onShow }) {
    const { name, color, count } = tag;

    return <Flex align="center" gap={8} style={{ minHeight: 40 }}>
        <Dropdown
            trigger={["click"]}
            menu={{
                items: TAG_COLORS.map(key => ({
                    key,
                    label: <Flex align="center" gap={8}><TagDot color={key} size={14}/>{key}</Flex>,
                    extra: key === color && <CheckOutlined/>,
                })),
                onClick: ({ key }) => key !== color && onEdit({ name, color: key }),
                style: { maxHeight: 320, overflowY: "auto" },
            }}
        >
            <Button type="text" icon={<TagDot color={color} size={14}/>} aria-label={`Color of ${name}: ${color}`}/>
        </Dropdown>
        <Typography.Text
            style={{ flex: 1, minWidth: 0, overflowWrap: "anywhere" }}
            editable={{
                tooltip: "Rename",
                maxLength: MAX_TAG_LENGTH,
                autoSize: true,
                onChange: typed => typed.trim() !== "" && typed.trim() !== name && onEdit({ name: typed, color }),
            }}
        >
            {name}
        </Typography.Text>
        <Button type="link" size="small" disabled={count === 0} onClick={onShow}>{formatCount(count, "item")}</Button>
        <Popconfirm
            title={`Delete the tag "${name}"?`}
            description={count > 0 ? `${formatCount(count, "item")} will lose it. No file is deleted.` : undefined}
            okText="Delete"
            okButtonProps={{ danger: true }}
            placement="topRight"
            onConfirm={onDelete}
        >
            <Button type="text" danger icon={<DeleteOutlined/>} aria-label={`Delete ${name}`}/>
        </Popconfirm>
    </Flex>;
}

/**
 * All the tags of the file manager, to rename, color and delete them. A new one is made by giving it to a file.
 *
 * @param {boolean} open
 * @param {() => void} onClose
 */
export default function ManageTagsDrawer({ open, onClose }) {
    const { api, tags, setTags, reloadTags, tagFilter, search } = useFileManager();
    const { size, resizable } = useDrawerSize("min(480px, 95vw)");

    React.useEffect(() => {
        if (open) {
            reloadTags();
        }
    }, [open, reloadTags]);

    const edit = (tag, change) => api.withErrorHandling().fmEditTag(tag.id, change).then(res => setTags(res.data), () => {});
    const remove = tag => api.withErrorHandling().fmDeleteTag(tag.id).then(res => {
        if (tagFilter.includes(tag.id)) {
            search({ tags: tagFilter.filter(id => id !== tag.id) });
        }
        setTags(res.data);
    }, () => {});

    return <Drawer
        open={open}
        title="Manage tags"
        placement="right"
        size={size}
        resizable={resizable}
        destroyOnHidden
        onClose={onClose}
    >
        {tags.length === 0
            ? <Empty description="No tags yet: add them from the preview or the menu of a file"/>
            : tags.map(tag => <TagRow
                key={tag.id}
                tag={tag}
                onEdit={change => edit(tag, change)}
                onDelete={() => remove(tag)}
                onShow={() => {
                    onClose();
                    search({ query: null, tags: [tag.id], inFolder: false });
                }}
            />)}
    </Drawer>;
}
