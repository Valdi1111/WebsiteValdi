import useManageLibrariesItem from "@BooksBundle/components/libraries/useManageLibrariesItem";
import PageLayout from "@CoreBundle/components/layout/PageLayout";
import React from "react";

/**
 * Layout of the pages that are in no library (no library yet, one that does not exist, an unknown address): the avatar
 * menu, without the navbar, whose pages all belong to a library.
 */
export default function LibrariesLayout({ children }) {
    const manageItem = useManageLibrariesItem();
    return <PageLayout dropdownItems={manageItem}>{children}</PageLayout>;
}
