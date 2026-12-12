import { Tag, Tooltip } from "antd";
import { WarningOutlined } from "@ant-design/icons";
import React from "react";

/**
 * Shown on a bookmark or note whose text the reader could not find in the book any more (see utils/textAnchor.js):
 * the book was edited there. It is not drawn in the pages; jumping to it opens its section.
 * @param {{item: {lost?: boolean}}} props
 * @returns {React.JSX.Element|null}
 */
export default function AnchorLostTag({ item }) {
    if (!item?.lost) {
        return null;
    }
    return (
        <Tooltip title="The book was edited and this text is no longer in it">
            <Tag color="warning" icon={<WarningOutlined/>}>Text not found</Tag>
        </Tooltip>
    );
}

/**
 * Where to jump for a bookmark or note: its CFI, or the start of its section when its text is lost.
 * @param {{cfi: string, lost?: boolean, section_href?: ?string}} item
 * @returns {string}
 */
export function jumpTarget(item) {
    return item.lost && item.section_href ? item.section_href : item.cfi;
}
