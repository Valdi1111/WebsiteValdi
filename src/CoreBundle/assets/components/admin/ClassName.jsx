import { Tooltip, Typography } from "antd";
import React from "react";

/**
 * A PHP class by its short name, with the whole one in the tooltip.
 *
 * @param {Object} props
 * @param {string} props.name
 * @param {string} [props.label] shown instead of the short name
 */
export default function ClassName({ name, label = name.split('\\').pop() }) {
    return <Tooltip title={name}>
        <Typography.Text strong>{label}</Typography.Text>
    </Tooltip>;
}
