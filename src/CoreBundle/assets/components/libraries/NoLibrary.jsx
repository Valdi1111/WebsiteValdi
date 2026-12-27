import { useLibraries } from "@CoreBundle/components/libraries/LibrariesContext";
import { PlusOutlined } from "@ant-design/icons";
import { Button, Empty, Flex } from "antd";
import React from "react";

/**
 * Shown when there is no library at all; the admins can add the first one from here
 */
export default function NoLibrary() {
    const { site, isAdmin, openManage } = useLibraries();

    return <Flex align="center" justify="center" style={{ height: '100%', width: '100%' }}>
        <title>{site.title}</title>
        <Empty description="There are no libraries yet">
            {isAdmin && <Button type="primary" icon={<PlusOutlined/>} onClick={openManage}>Add a library</Button>}
        </Empty>
    </Flex>;
}
