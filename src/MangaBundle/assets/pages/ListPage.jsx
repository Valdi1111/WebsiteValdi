import React from "react";
import { App, Button, Grid, Tooltip } from "antd";
import { CloudSyncOutlined, FolderOpenOutlined } from "@ant-design/icons";
import { MEDIA_TYPE_TAG_COLOR, NSFW_CATALOG, progressText } from "@AnimeBundle/components/list-anime/listAnimeCatalogs";
import { useTracker } from "@AnimeBundle/components/TrackerContext";
import TrackerSelector from "@AnimeBundle/components/TrackerSelector";
import { errorDetail } from "@CoreBundle/api-utils";
import DetailDrawer from "@CoreBundle/components/detail/DetailDrawer";
import RemoteTable from "@CoreBundle/components/standard-table/RemoteTable";
import { formatCount } from "@CoreBundle/format-utils";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import ListLinkDrawer from "@MangaBundle/components/list/ListLinkDrawer";
import ListMangaDetail from "@MangaBundle/components/list/ListMangaDetail";
import { MANGA_MEDIA_TYPE_CATALOG, MANGA_STATUS_CATALOG, OWNED_FILTER_CATALOG } from "@MangaBundle/components/list/listMangaCatalogs";
import OwnedLink from "@MangaBundle/components/list/OwnedLink";
import useIsMangaAdmin from "@MangaBundle/components/useIsMangaAdmin";

const { useBreakpoint } = Grid;

/**
 * The manga list of the user (`/list`) on the tracker selected in the page, as the last refresh read it, with what the
 * user owns of each entry. A row opens its detail in the detail drawer.
 *
 * Admins get "Sync", which reads the list of this tracker again, "Find owned", which looks for the owned series and
 * shelves by title, and in the detail "Edit link", a drawer above it.
 */
export default function ListPage() {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;

    const { tracker } = useTracker();
    const isAdmin = useIsMangaAdmin();
    const { message } = App.useApp();
    const api = useBackendApi();
    // The entry in the drawer, {tracker, id}: it stays there while the drawer closes
    const [detail, setDetail] = React.useState(null);
    const [detailOpen, setDetailOpen] = React.useState(false);
    // The entry in the drawer of its link: ListEntryDetail
    const [edited, setEdited] = React.useState(null);
    const [editOpen, setEditOpen] = React.useState(false);
    // Another one loads the rows and the detail again
    const [linksVersion, setLinksVersion] = React.useState(0);
    const reload = () => setLinksVersion(version => version + 1);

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
            title: "Owned",
            dataIndex: "owned",
            filterType: "tags",
            tagCatalog: OWNED_FILTER_CATALOG,
            render: owned => owned && <OwnedLink owned={owned} />,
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
            .refreshList(tracker)
            .then(() => {
                message.open({
                    key: "list-manga-refresh-loader",
                    type: "success",
                    content: "Refreshing manga list...",
                    duration: 2.5,
                });
            }, () => {});
    };

    const findOwned = () => {
        const key = "list-manga-find-owned";
        message.open({ key, type: "loading", content: "Looking for what you own...", duration: 0 });
        api.findOwned().then(({ data }) => {
            message.success({ key, content: `${formatCount(data.added, "new link")}, ${data.linked} on the two trackers` });
            reload();
        }, err => message.error({ key, content: errorDetail(err) }));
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
            <title>List</title>
            <DetailDrawer open={detailOpen} onClose={() => setDetailOpen(false)}>
                {detail && <ListMangaDetail
                    key={`${detail.tracker} ${detail.id}`}
                    {...detail}
                    version={linksVersion}
                    onEditLink={entry => {
                        setEdited(entry);
                        setEditOpen(true);
                    }}
                />}
            </DetailDrawer>
            {edited && <ListLinkDrawer detail={edited} open={editOpen} onClose={() => setEditOpen(false)} onSaved={reload} />}
            <RemoteTable
                key={tracker}
                title="List"
                subtitle="Your manga and light novels on the tracker, with how far you are"
                columns={columns}
                reloadSignal={linksVersion}
                // A silent reload shows no error toast: the rows shown stay
                fetchData={(params, options) => (options?.silent ? api : api.withErrorHandling()).getListTable(tracker, params)}
                extraToolbarActions={
                    <div style={{ display: "flex", gap: 8, alignItems: "center" }}>
                        <TrackerSelector />
                        {isAdmin && (
                            <>
                                <Tooltip title="Looks for the series of the libraries and the shelves of the books that have the title of an entry">
                                    <Button icon={<FolderOpenOutlined />} onClick={findOwned} aria-label="Find owned">
                                        Find owned
                                    </Button>
                                </Tooltip>
                                <Button type="primary" icon={<CloudSyncOutlined />} onClick={handleRefreshCache}>
                                    Sync
                                </Button>
                            </>
                        )}
                    </div>
                }
                onRow={(record) => ({
                    onClick: () => {
                        setDetail({ tracker, id: record.id });
                        setDetailOpen(true);
                    },
                })}
            />
        </div>
    );
}
