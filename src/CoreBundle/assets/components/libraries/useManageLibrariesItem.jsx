import { useLibraries } from "@CoreBundle/components/libraries/LibrariesContext";
import { SettingOutlined } from "@ant-design/icons";
import React from "react";

/**
 * "Manage libraries" as the item of a menu, for the admins of the libraries only
 *
 * @returns {Object[]} one item, or none
 */
export default function useManageLibrariesItem() {
    const { isAdmin, openManage } = useLibraries();
    return React.useMemo(() => isAdmin
        ? [{ key: 'manageLibraries', label: 'Manage libraries', icon: <SettingOutlined/>, onClick: openManage }]
        : [], [isAdmin, openManage]);
}
