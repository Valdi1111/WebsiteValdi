import PageLayout from "@CoreBundle/components/layout/PageLayout";
import { LibraryContext } from "@CoreBundle/components/libraries/LibrariesContext";
import LibrarySelector from "@CoreBundle/components/libraries/LibrarySelector";
import useManageLibrariesItem from "@CoreBundle/components/libraries/useManageLibrariesItem";
import { LIST_PATH } from "@MangaBundle/utils/paths";
import { BookOutlined, FolderOpenOutlined, UnorderedListOutlined } from "@ant-design/icons";
import { Link } from "react-router";
import React from "react";

/** Outside of a library, the addresses that lead to the one shown last */
const LAST_LIBRARY = { library: '/', files: '/files' };

const navbarItems = paths => [
    {
        key: 'library',
        label: <Link to={paths.library}>Library</Link>,
        pathname_regex: /^\/(libraries\/\d+(\/series\/.*)?)?$/,
        icon: <BookOutlined/>
    },
    {
        key: 'list',
        label: <Link to={LIST_PATH}>List</Link>,
        pathname_regex: /^\/list$/,
        icon: <UnorderedListOutlined/>
    },
    {
        key: 'files',
        label: <Link to={paths.files}>Files</Link>,
        // With the open folder after it
        pathname_regex: /^(\/libraries\/\d+)?\/files(\/|$)/,
        icon: <FolderOpenOutlined/>
    },
];

/**
 * Layout of the pages: the navbar, with the library selector in the pages of a library. The list is in no library.
 */
export default function MainLayout({ children }) {
    const library = React.useContext(LibraryContext);
    const items = React.useMemo(() => navbarItems(library?.paths ?? LAST_LIBRARY), [library]);
    const manageItem = useManageLibrariesItem();

    return <PageLayout
        navbarItems={items}
        navbarExtra={library && <LibrarySelector/>}
        dropdownItems={manageItem}
        children={children}
    />;
}
