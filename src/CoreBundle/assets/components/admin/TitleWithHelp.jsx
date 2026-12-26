import { InfoCircleOutlined } from "@ant-design/icons";
import { Flex, theme, Tooltip, Typography } from "antd";
import React from "react";

/**
 * Title of a table, with an icon that explains it in a tooltip.
 *
 * @param {{ title: string, help: string }} props
 */
export default function TitleWithHelp({ title, help }) {
    const { token } = theme.useToken();

    return <Flex gap={6} align="center">
        <Typography.Text strong style={{ fontSize: token.fontSizeLG }}>{title}</Typography.Text>
        <Tooltip title={help} trigger={['hover', 'focus']}>
            <InfoCircleOutlined tabIndex={0} aria-label={help} style={{ color: token.colorTextSecondary }}/>
        </Tooltip>
    </Flex>;
}
