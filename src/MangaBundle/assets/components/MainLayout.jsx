import PageLayout from "@CoreBundle/components/layout/PageLayout";
import { paths } from "@MangaBundle/utils/paths";
import { BookOutlined, FolderOpenOutlined } from "@ant-design/icons";
import { Link } from "react-router";
import React from "react";

const ITEMS = [
    {
        key: 'library',
        label: <Link to={paths.library}>Library</Link>,
        pathname_regex: /^\/(series\/.*)?$/,
        icon: <BookOutlined/>
    },
    {
        key: 'files',
        label: <Link to={paths.files}>Files</Link>,
        // With the open folder after it
        pathname_regex: /^\/files(\/|$)/,
        icon: <FolderOpenOutlined/>
    },
];

export default function MainLayout({ children }) {
    return <PageLayout navbarItems={ITEMS} children={children}/>;
}
