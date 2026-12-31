import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import { MAX_TAG_LENGTH } from "@CoreBundle/components/file-manager/tags/fileTags";
import TagDot from "@CoreBundle/components/file-manager/tags/TagDot";
import { Flex, Select, Tag } from "antd";
import React from "react";

/**
 * A field with the names of some tags, which completes them with the ones of the file manager.
 *
 * @param {string} [mode] "tags" also takes a name that is not among them, "multiple" does not
 * @param {(import("@CoreBundle/components/file-manager/tags/fileTags").FileTag & {note?: string})[]} [options] the tags
 *        to choose from, when they are not all of them. `note`: what to say at the end of the row
 * @param {Object} props of the Select. Its value has names, not ids
 */
export default function TagSelect({ mode = "tags", options, ...props }) {
    const { tags } = useFileManager();
    const colors = new Map(tags.map(({ name, color }) => [name, color]));

    return <Select
        mode={mode}
        style={{ width: "100%" }}
        tokenSeparators={[","]}
        maxLength={MAX_TAG_LENGTH}
        options={(options ?? tags).map(tag => ({ value: tag.name, label: tag.name, tag }))}
        optionRender={({ data, value }) => <Flex align="center" gap={8}>
            {data.tag && <TagDot color={data.tag.color}/>}
            <span style={{ flex: 1, minWidth: 0, overflow: "hidden", textOverflow: "ellipsis" }}>
                {data.tag ? value : `New tag: ${value}`}
            </span>
            {data.tag?.note && <span style={{ opacity: 0.65 }}>{data.tag.note}</span>}
        </Flex>}
        tagRender={({ value, closable, onClose }) => <Tag
            color={colors.get(value)}
            closable={closable}
            onClose={onClose}
            // Or a click on the tag would open the list
            onMouseDown={event => {
                event.preventDefault();
                event.stopPropagation();
            }}
            style={{ marginInlineEnd: 4, maxWidth: "100%", overflow: "hidden", textOverflow: "ellipsis" }}
        >
            {value}
        </Tag>}
        {...props}
    />;
}
