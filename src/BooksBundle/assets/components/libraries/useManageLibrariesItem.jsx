import { useLibraries } from "@BooksBundle/components/libraries/LibrariesContext";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import { SettingOutlined } from "@ant-design/icons";
import React from "react";

/**
 * "Manage libraries" as the item of a menu, for the books admins only
 *
 * @returns {Object[]} one item, or none
 */
export default function useManageLibrariesItem() {
    const { openManage } = useLibraries();
    const isAdmin = useIsBooksAdmin();
    return React.useMemo(() => isAdmin
        ? [{ key: 'manageLibraries', label: 'Manage libraries', icon: <SettingOutlined/>, onClick: openManage }]
        : [], [isAdmin, openManage]);
}
