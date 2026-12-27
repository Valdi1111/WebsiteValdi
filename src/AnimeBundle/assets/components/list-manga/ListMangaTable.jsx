import React from "react";
import { App, Button, Grid } from "antd";
import { CloudSyncOutlined } from "@ant-design/icons";
import { MEDIA_TYPE_TAG_COLOR, NSFW_CATALOG, progressText } from "@AnimeBundle/components/list-anime/listAnimeCatalogs";
import { MANGA_MEDIA_TYPE_CATALOG, MANGA_STATUS_CATALOG } from "@AnimeBundle/components/list-manga/listMangaCatalogs";
import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { useDetailDrawer } from "@AnimeBundle/components/detail/DetailDrawerContext";
import { useTracker } from "@AnimeBundle/components/TrackerContext";
import useIsAnimeAdmin from "@AnimeBundle/components/useIsAnimeAdmin";
import RemoteTable from "@CoreBundle/components/standard-table/RemoteTable.jsx";
import TrackerSelector from "@AnimeBundle/components/TrackerSelector.jsx";

const { useBreakpoint } = Grid;

/**
 * The cached manga list of the tracker selected in the page. A row opens the manga detail in the detail drawer (for
 * this tracker); "Sync" (admins only) refreshes the cached list from the tracker.
 */
export default function ListMangaTable() {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;

    const { tracker } = useTracker();
    const { openDetail } = useDetailDrawer();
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
            title: "Volumes",
            dataIndex: "num_volumes",
            sorter: true,
            filterType: "number",
        },
        {
            title: "Chapters",
            dataIndex: "num_chapters",
            sorter: true,
            filterType: "number",
        },
        {
            title: "Volumes Read",
            dataIndex: "num_volumes_read",
            sorter: true,
            filterType: "number",
            hidden: true,
            render: (read, record) => progressText(read, record.num_volumes),
        },
        {
            title: "Chapters Read",
            dataIndex: "num_chapters_read",
            sorter: true,
            filterType: "number",
            render: (read, record) => progressText(read, record.num_chapters),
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
            tagCatalog: MANGA_MEDIA_TYPE_CATALOG,
        },
        {
            title: "Status",
            dataIndex: "status",
            valueType: "tags",
            filterType: "tags",
            tagCatalog: MANGA_STATUS_CATALOG,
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
            .listManga()
            .refresh(tracker)
            .then(() => {
                message.open({
                    key: "list-manga-refresh-loader",
                    type: "success",
                    content: "Refreshing manga list...",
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
                title="Manga Library"
                subtitle="Browse, filter, and track synced manga chapters and publication states"
                columns={columns}
                fetchData={(params) => api.withErrorHandling().listManga().table(tracker, params)}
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
                    onClick: () => openDetail({ type: "list_manga", tracker, id: record.id }),
                })}
            />
        </div>
    );
}
