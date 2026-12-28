import { useLibraries } from "@CoreBundle/components/libraries/LibrariesContext";
import LibrariesLayout from "@CoreBundle/components/libraries/LibrariesLayout";
import NoLibrary from "@CoreBundle/components/libraries/NoLibrary";
import useManageLibrariesItem from "@CoreBundle/components/libraries/useManageLibrariesItem";
import PageLayout from "@CoreBundle/components/layout/PageLayout";
import React from "react";

/**
 * Layout of the home page, which is in no library: the navbar without the selector. Without any library there is nothing
 * the navbar could lead to, and the page says so.
 *
 * @param {Object[]} navbarItems as PageLayout takes them, with the addresses without a library
 * @param {React.ReactNode} children
 */
export default function DashboardLayout({ navbarItems, children }) {
    const { libraries } = useLibraries();
    const manageItem = useManageLibrariesItem();

    if (libraries?.length === 0) {
        return <LibrariesLayout><NoLibrary/></LibrariesLayout>;
    }
    return <PageLayout navbarItems={navbarItems} dropdownItems={manageItem}>{children}</PageLayout>;
}
