import DashboardLayout from "@CoreBundle/components/dashboard/DashboardLayout";
import PageLayout from "@CoreBundle/components/layout/PageLayout";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import LibrarySelector from "@CoreBundle/components/libraries/LibrarySelector";
import useManageLibrariesItem from "@CoreBundle/components/libraries/useManageLibrariesItem";
import MangaLive from "@MangaBundle/components/live/MangaLive";
import { LAST_LIBRARY_PATHS } from "@MangaBundle/utils/paths";
import { BookOutlined, FolderOpenOutlined, HomeOutlined } from "@ant-design/icons";
import { Link } from "react-router";
import React from "react";

const navbarItems = paths => [
    {
        key: 'home',
        label: <Link to="/">Home</Link>,
        pathname_regex: /^\/$/,
        icon: <HomeOutlined/>
    },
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

    return <MangaLive>
        <PageLayout
            navbarItems={items}
            navbarExtra={<LibrarySelector/>}
            dropdownItems={manageItem}
            children={children}
        />
    </MangaLive>;
}

const HOME_ITEMS = navbarItems(LAST_LIBRARY_PATHS);

/**
 * Layout of the home page, which is in no library: the navbar leads to the library shown last.
 */
export function HomeLayout({ children }) {
    return <MangaLive><DashboardLayout navbarItems={HOME_ITEMS}>{children}</DashboardLayout></MangaLive>;
}
