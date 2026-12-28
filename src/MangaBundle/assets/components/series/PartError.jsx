import { FileZipOutlined } from "@ant-design/icons";
import { Button, Typography } from "antd";
import React from "react";

/**
 * Why a part cannot be read. For a RAR an admin can convert it.
 *
 * @param {Object} props
 * @param {Object} props.part
 * @param {?import("@MangaBundle/components/series/partMenu").AdminPartActions} props.admin
 */
export default function PartError({ part, admin }) {
    return <div style={{ fontSize: 12 }}>
        <Typography.Text type="danger" style={{ fontSize: 'inherit' }}>{part.error}</Typography.Text>
        {part.convertible && admin && <Button
            size="small"
            icon={<FileZipOutlined/>}
            disabled={admin.converting}
            onClick={() => admin.convert(part)}
            style={{ display: 'flex', marginTop: 4 }}
        >
            Convert to CBZ
        </Button>}
    </div>;
}
