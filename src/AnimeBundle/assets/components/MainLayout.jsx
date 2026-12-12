import PageLayout from "@CoreBundle/components/layout/PageLayout";
import useIsAnimeAdmin from "@AnimeBundle/components/useIsAnimeAdmin";
import {
    DownloadOutlined,
    FileSearchOutlined,
    FolderOpenOutlined,
    FolderOutlined,
    UnorderedListOutlined
} from "@ant-design/icons";
import { Link } from "react-router";
import React from "react";

/**
 * The layout of the anime pages, with their menu. "Library Check" is listed only for anime admins (its API is admin
 * only; the route redirects the other users to Downloads), and only once the user is loaded.
 */
export default function MainLayout({ children }) {
    const isAdmin = useIsAnimeAdmin();

    return <PageLayout
        navbarItems={[
            {
                key: 1,
                label: <Link to="/downloads">Downloads</Link>,
                pathname_regex: /^\/downloads$/,
                icon: <DownloadOutlined/>
            },
            {
                key: 2,
                label: <Link to="/season-folders">Season Folders</Link>,
                pathname_regex: /^\/season-folders$/,
                icon: <FolderOutlined/>
            },
            isAdmin && {
                key: 3,
                label: <Link to="/library-check">Library Check</Link>,
                pathname_regex: /^\/library-check$/,
                icon: <FileSearchOutlined/>
            },
            {
                key: 4,
                label: <Link to="/list-anime">List Anime</Link>,
                pathname_regex: /^\/list-anime$/,
                icon: <UnorderedListOutlined/>
            },
            {
                key: 5,
                label: <Link to="/list-manga">List Manga</Link>,
                pathname_regex: /^\/list-manga$/,
                icon: <UnorderedListOutlined/>
            },
            {
                key: 6,
                label: <Link to="/files">Files</Link>,
                pathname_regex: /^\/files$/,
                icon: <FolderOpenOutlined/>
            },
        ].filter(Boolean)}
        children={children}
    />;

}
