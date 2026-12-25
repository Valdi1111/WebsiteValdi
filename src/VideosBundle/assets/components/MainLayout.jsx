import PageLayout from "@CoreBundle/components/layout/PageLayout";
import { FolderOpenOutlined } from "@ant-design/icons";
import { Link } from "react-router";
import React from "react";

export default function MainLayout({ children }) {

    return <PageLayout
        navbarItems={[
            {
                key: 1,
                label: <Link to="/files">Files</Link>,
                // With the open folder after it
                pathname_regex: /^\/files(\/|$)/,
                icon: <FolderOpenOutlined/>
            },
        ]}
        children={children}
    />;

}