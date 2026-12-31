import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import TagDot from "@CoreBundle/components/file-manager/tags/TagDot";
import { CheckOutlined, SettingOutlined, TagsOutlined } from "@ant-design/icons";
import { Button, Dropdown, Flex, Tooltip } from "antd";
import React from "react";

const MANAGE = "manage";

/**
 * The button next to the search field with the tags to look for: the files and folders with all the ones chosen are shown
 * as the results of a search, which the text of the field narrows. The list stays open while they are chosen.
 *
 * Who may write also opens "Manage tags" from here. The others do not see the button until there is a tag.
 */
export default function TagFilter() {
    const { tags, reloadTags, tagFilter, search, manageTags, readOnly, isMobile } = useFileManager();
    const [open, setOpen] = React.useState(false);

    if (readOnly && tags.length === 0) {
        return null;
    }

    const toggle = id => search({ tags: tagFilter.includes(id) ? tagFilter.filter(other => other !== id) : [...tagFilter, id] });
    const items = tags.map(({ id, name, color, count }) => ({
        key: String(id),
        label: <Flex align="center" gap={8}><TagDot color={color}/>{name}</Flex>,
        extra: tagFilter.includes(id) ? <CheckOutlined/> : count,
    }));
    if (tags.length === 0) {
        items.push({ key: "none", label: "No tags yet: add them from the preview or the menu of a file", disabled: true });
    }

    // On a phone the tooltip would stay open over the list
    return <Tooltip title={isMobile || open ? null : "Filter by tag"}><Dropdown
        trigger={["click"]}
        placement="bottomRight"
        open={open}
        onOpenChange={(next, { source }) => {
            // A click on a tag does not close it
            if (source === "menu") {
                return;
            }
            setOpen(next);
            if (next) {
                reloadTags();
            }
        }}
        menu={{
            items: readOnly ? items : [...items, { type: "divider" }, { key: MANAGE, label: "Manage tags", icon: <SettingOutlined/> }],
            selectedKeys: tagFilter.map(String),
            onClick: ({ key }) => {
                if (key === MANAGE) {
                    setOpen(false);
                    manageTags();
                } else {
                    toggle(Number(key));
                }
            },
            style: { maxWidth: 320, maxHeight: "min(420px, 70vh)", overflowY: "auto" },
        }}
    >
        <Button
            icon={<TagsOutlined/>}
            type={tagFilter.length > 0 ? "primary" : "default"}
            aria-label="Filter by tag"
            aria-pressed={tagFilter.length > 0}
        />
    </Dropdown></Tooltip>;
}
