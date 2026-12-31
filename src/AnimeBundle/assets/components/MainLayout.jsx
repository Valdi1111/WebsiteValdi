import PageLayout from "@CoreBundle/components/layout/PageLayout";
import useIsAnimeAdmin from "@AnimeBundle/components/useIsAnimeAdmin";
import { useDownloadsLive } from "@AnimeBundle/components/downloads/live/DownloadsLiveContext";
import { FILMS_LIBRARY, SERIES_LIBRARY } from "@AnimeBundle/components/libraryPaths";
import { SyncOutlined } from "@ant-design/icons";
import { Tag, Tooltip } from "antd";
import {
    DashboardOutlined,
    DownloadOutlined,
    FileSearchOutlined,
    FolderOpenOutlined,
    FolderOutlined,
    PlaySquareOutlined,
    SettingOutlined,
    UnorderedListOutlined,
    VideoCameraOutlined
} from "@ant-design/icons";
import { Link } from "react-router";
import React from "react";

/**
 * The label of the "Downloads" menu entry: the link, plus a small "in progress" tag (a spinning icon and the number of
 * downloads running right now) when there is at least one; nothing when none, or while the number is unknown. A plain
 * inline tag inside the label, so it shows the same in the horizontal menu and in its "···" overflow on a phone.
 *
 * @param {?number} running the running counter of DownloadsLiveProvider
 */
function DownloadsLabel({ running }) {
    return (
        <Link to="/downloads">
            Downloads
            {running > 0 && (
                <Tooltip title={running === 1 ? "1 download running" : `${running} downloads running`}>
                    <Tag
                        variant="filled"
                        color="processing"
                        icon={<SyncOutlined spin />}
                        style={{ marginInlineStart: 8, marginInlineEnd: 0, paddingInline: 6, lineHeight: "20px", verticalAlign: "middle" }}
                    >
                        {running}
                    </Tag>
                </Tooltip>
            )}
        </Link>
    );
}

/**
 * The layout of the anime pages, with their menu. "Dashboard", "Library Check" and "Settings" are listed only for anime
 * admins (their API is admin only; the route redirects the other users to Downloads), and only once the user is loaded.
 * "Downloads" shows how many downloads are running right now (the live counter of DownloadsLiveProvider), when there are
 * some.
 *
 * The file manager of each library is an entry of its own, "Series Files" and "Film Files"; with the series library
 * alone the entry is just "Files".
 *
 * @param {string[]} libraries keys of the libraries that exist
 * @param {React.ReactNode} children the page
 */
export default function MainLayout({ libraries, children }) {
    const isAdmin = useIsAnimeAdmin();
    const { running } = useDownloadsLive();
    const hasFilms = libraries.includes(FILMS_LIBRARY);

    return <PageLayout
        navbarItems={[
            isAdmin && {
                key: 0,
                label: <Link to="/">Dashboard</Link>,
                pathname_regex: /^\/$/,
                icon: <DashboardOutlined/>
            },
            {
                key: 1,
                label: <DownloadsLabel running={running}/>,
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
                label: <Link to={`/files/${SERIES_LIBRARY}`}>{hasFilms ? "Series Files" : "Files"}</Link>,
                pathname_regex: /^\/files\/series(\/|$)/,
                icon: hasFilms ? <PlaySquareOutlined/> : <FolderOpenOutlined/>
            },
            hasFilms && {
                key: 6,
                label: <Link to={`/files/${FILMS_LIBRARY}`}>Film Files</Link>,
                pathname_regex: /^\/files\/films(\/|$)/,
                icon: <VideoCameraOutlined/>
            },
            isAdmin && {
                key: 7,
                label: <Link to="/settings">Settings</Link>,
                pathname_regex: /^\/settings$/,
                icon: <SettingOutlined/>
            },
        ].filter(Boolean)}
        children={children}
    />;

}
