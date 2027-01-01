import { Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * A redeem code with its copy button, the same on every page of the codes.
 *
 * @param {Object} props
 * @param {string} props.code
 * @param {Array<?string>} [props.details] small lines below the code; the empty ones are left out
 */
export default function CodeText({ code, details = [] }) {
    return <>
        <Text copyable={{ text: code }} style={{ fontFamily: "monospace", wordBreak: "break-all" }}>
            {code}
        </Text>
        {details.filter(Boolean).map((detail) => (
            <Text key={detail} type="secondary" style={{ display: "block", fontSize: 12 }}>{detail}</Text>
        ))}
    </>;
}
