import { DeleteOutlined } from "@ant-design/icons";
import { Tag } from "antd";
import React from "react";

/**
 * Over the cover of what is gone from the disk: a bin, over a red tint. The box of the cover has a position of its own.
 *
 * @param {number} [size] of the bin
 */
export function MissingCover({ size = 36 }) {
    return <span
        title="Not on the disk"
        style={{
            position: 'absolute',
            inset: 0,
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            fontSize: size,
            color: '#fff',
            background: 'rgba(140, 0, 0, 0.55)',
        }}
    >
        <DeleteOutlined/>
    </span>;
}

/**
 * How many books or volumes of a series that is there are gone from the disk
 *
 * @param {number} count
 * @param {string} title
 */
export function MissingTag({ count, title }) {
    return <Tag color="red" icon={<DeleteOutlined/>} title={title} style={{ marginInlineEnd: 0, flex: 'none' }}>{count.toLocaleString()}</Tag>;
}
