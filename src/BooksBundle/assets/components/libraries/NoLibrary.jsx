import { useLibraries } from "@BooksBundle/components/libraries/LibrariesContext";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import { PlusOutlined } from "@ant-design/icons";
import { Button, Empty, Flex } from "antd";
import React from "react";

/**
 * Shown when there is no library at all; the books admins can add the first one from here
 */
export default function NoLibrary() {
    const { openManage } = useLibraries();
    const isAdmin = useIsBooksAdmin();

    return <Flex align="center" justify="center" style={{ height: '100%', width: '100%' }}>
        <title>Books</title>
        <Empty description="There are no libraries yet">
            {isAdmin && <Button type="primary" icon={<PlusOutlined/>} onClick={openManage}>Add a library</Button>}
        </Empty>
    </Flex>;
}
