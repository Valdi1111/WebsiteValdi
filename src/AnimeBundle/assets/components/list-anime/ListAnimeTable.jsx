import React from "react";
import { App, Button, Grid } from "antd";
import { CloudSyncOutlined } from "@ant-design/icons";
import {
    ANIME_MEDIA_TYPE_CATALOG,
    ANIME_STATUS_CATALOG,
    MEDIA_TYPE_TAG_COLOR,
    NSFW_CATALOG,
    progressText,
} from "@AnimeBundle/components/list-anime/listAnimeCatalogs";
import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { MISSING_FILTER_CATALOG, MissingCount } from "@AnimeBundle/components/season-folders/MissingEpisodes";
import { useDetailDrawer } from "@AnimeBundle/components/detail/DetailDrawerContext";
import { useTracker } from "@AnimeBundle/components/TrackerContext";
import useIsAnimeAdmin from "@AnimeBundle/components/useIsAnimeAdmin";
import RemoteTable from "@CoreBundle/components/standard-table/RemoteTable.jsx";
import TrackerSelector from "@AnimeBundle/components/TrackerSelector.jsx";

const { useBreakpoint } = Grid;

/**
 * The cached anime list of the tracker selected in the page. A row opens the anime detail in the detail drawer (for
 * this tracker); "Sync" (admins only) refreshes the cached list from the tracker.
 *
 * The "Missing" column counts the missing episodes of the anime that are downloaded automatically (by their list status),
 * with or without season folder; nothing for the others and for a film. As in the season folders table, it comes from the
 * downloads only, and a change made from a detail reloads the rows silently.
 */
export default function ListAnimeTable() {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;

    const { tracker } = useTracker();
    const { openDetail, libraryVersion, downloadsVersion } = useDetailDrawer();
    const isAdmin = useIsAnimeAdmin();
    const { message } = App.useApp();
    const api = useBackendApi();

    const columns = [
        {
            title: "ID",
            dataIndex: "id",
            fixed: "left",
            sorter: true,
            filterType: "number",
            filterOperators: ["eq", "gt", "lt"],
        },
        {
            title: "Title",
            dataIndex: "title",
            sorter: true,
            filterType: "text",
        },
        {
            title: "English Title",
            dataIndex: "title_en",
            filterType: "text",
            hidden: true,
        },
        {
            title: "Episodes",
            dataIndex: "num_episodes",
            sorter: true,
            filterType: "number",
        },
        {
            title: "Watched",
            dataIndex: "num_episodes_watched",
            sorter: true,
            filterType: "number",
            render: (watched, record) => progressText(watched, record.num_episodes),
        },
        {
            title: "Score",
            dataIndex: "score",
            sorter: true,
            filterType: "number",
        },
        {
            title: "Type",
            dataIndex: "media_type",
            valueType: "tags",
            filterType: "tags",
            tagColor: MEDIA_TYPE_TAG_COLOR,
            tagCatalog: ANIME_MEDIA_TYPE_CATALOG,
        },
        {
            title: "Status",
            dataIndex: "status",
            valueType: "tags",
            filterType: "tags",
            tagCatalog: ANIME_STATUS_CATALOG,
        },
        {
            title: "Missing",
            dataIndex: "missing",
            align: "center",
            filterType: "tags",
            tagCatalog: MISSING_FILTER_CATALOG,
            render: missing => <MissingCount missing={missing} />,
        },
        {
            title: "NSFW",
            dataIndex: "nsfw",
            valueType: "tags",
            filterType: "tags",
            tagCatalog: NSFW_CATALOG,
            hidden: true,
        },
    ];

    const handleRefreshCache = () => {
        api.withErrorHandling()
            .listAnime()
            .refresh(tracker)
            .then(() => {
                message.open({
                    key: "list-anime-refresh-loader",
                    type: "success",
                    content: "Refreshing anime list cache...",
                    duration: 2.5,
                });
            });
    };

    return (
        <div
            style={{
                flex: 1,
                padding: isMobile ? "12px 10px" : 24,
                overflowY: "auto",
                boxSizing: "border-box",
            }}
        >
            <RemoteTable
                key={tracker}
                title="Anime Library"
                subtitle="Browse, filter, and track synced anime episodes and publication states"
                columns={columns}
                reloadSignal={`${libraryVersion}-${downloadsVersion}`}
                // A silent reload shows no error toast: the rows shown stay
                fetchData={(params, options) => options?.silent
                    ? api.listAnime().table(tracker, params)
                    : api.withErrorHandling().listAnime().table(tracker, params)}
                extraToolbarActions={
                    <div style={{ display: "flex", gap: 8, alignItems: "center" }}>
                        <TrackerSelector />
                        {isAdmin && (
                            <Button type="primary" icon={<CloudSyncOutlined />} onClick={handleRefreshCache}>
                                Sync
                            </Button>
                        )}
                    </div>
                }
                onRow={(record) => ({
                    onClick: () => openDetail({ type: "list_anime", tracker, id: record.id }),
                })}
            />
        </div>
    );
}
