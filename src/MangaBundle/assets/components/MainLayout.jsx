import PageLayout from "@CoreBundle/components/layout/PageLayout";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import LibrarySelector from "@CoreBundle/components/libraries/LibrarySelector";
import useManageLibrariesItem from "@CoreBundle/components/libraries/useManageLibrariesItem";
import { BookOutlined, FolderOpenOutlined } from "@ant-design/icons";
import { Link } from "react-router";
import React from "react";

const navbarItems = paths => [
    {
        key: 'library',
        label: <Link to={paths.library}>Library</Link>,
        pathname_regex: /^\/libraries\/\d+(\/series\/.*)?$/,
        icon: <BookOutlined/>
    },
    {
        key: 'files',
        label: <Link to={paths.files}>Files</Link>,
        // With the open folder after it
        pathname_regex: /^\/libraries\/\d+\/files(\/|$)/,
        icon: <FolderOpenOutlined/>
    },
];

/**
 * Layout of the pages of a library: the navbar with the library selector.
 */
export default function MainLayout({ children }) {
    const { paths } = useLibrary();
    const items = React.useMemo(() => navbarItems(paths), [paths]);
    const manageItem = useManageLibrariesItem();

    return <PageLayout
        navbarItems={items}
        navbarExtra={<LibrarySelector/>}
        dropdownItems={manageItem}
        children={children}
    />;
}
