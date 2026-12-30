import { operationsTopic } from "@CoreBundle/components/activity/activities";
import ActivityProvider from "@CoreBundle/components/activity/ActivityProvider";
import PageLayout from "@CoreBundle/components/layout/PageLayout";
import LiveProvider from "@CoreBundle/components/live/LiveProvider";
import useIsVideosAdmin from "@VideosBundle/components/useIsVideosAdmin";
import { FolderOpenOutlined } from "@ant-design/icons";
import { Link } from "react-router";
import React from "react";

/**
 * The header, with the files that the worker copies for the admins: the other users open no connection. The player page is
 * outside of this layout.
 */
export default function MainLayout({ children }) {
    const isAdmin = useIsVideosAdmin();

    return <LiveProvider topics={isAdmin ? operationsTopic('videos') : null}>
        <ActivityProvider site="videos" enabled={isAdmin}>
            <PageLayout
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
            />
        </ActivityProvider>
    </LiveProvider>;

}
