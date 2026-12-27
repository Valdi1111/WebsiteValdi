import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import { MEDIA_TYPE_TAG_COLOR, NSFW_CATALOG, progressText } from "@AnimeBundle/components/list-anime/listAnimeCatalogs";
import { CatalogTag } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { errorDetail } from "@CoreBundle/api-utils";
import { DetailDescriptions, DetailLayout } from "@CoreBundle/components/detail/DetailDrawer";
import { useCurrentUser } from "@CoreBundle/components/user/CurrentUserContext";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import { isNovel, MANGA_MEDIA_TYPE_CATALOG, MANGA_STATUS_CATALOG } from "@MangaBundle/components/list/listMangaCatalogs";
import OwnedLink from "@MangaBundle/components/list/OwnedLink";
import useIsMangaAdmin from "@MangaBundle/components/useIsMangaAdmin";
import { LinkOutlined } from "@ant-design/icons";
import { Button, Tag, Typography } from "antd";
import React from "react";

const { Text } = Typography;

const noMargin = { marginInlineEnd: 0 };

/**
 * The detail of an entry of the list, in the detail drawer: its title with the status and media type tags (the catalogs
 * of the list), the tracker link, what the user owns of it, nsfw, the volumes and chapters read, the score and the
 * titles. "Edit link" (admins, with the role of the books for a light novel) chooses what it is linked to.
 *
 * @param {string} tracker
 * @param {number} id
 * @param {number} version another one loads the entry again
 * @param {(detail: Object) => void} onEditLink ListEntryDetail
 */
export default function ListMangaDetail({ tracker, id, version, onEditLink }) {
    const api = useBackendApi();
    const isAdmin = useIsMangaAdmin();
    const { user } = useCurrentUser();
    const { label: trackerLabel, buildMangaUrl } = TRACKER_CATALOG[tracker];

    // ListEntryDetail
    const [detail, setDetail] = React.useState(null);
    const data = detail?.entry;
    const [error, setError] = React.useState(null);

    React.useEffect(() => {
        let active = true;
        api.getListEntry(tracker, id).then(res => {
            if (active) {
                setDetail(res.data);
                setError(null);
            }
        }, err => {
            if (active) {
                setError(errorDetail(err));
            }
        });
        return () => {
            active = false;
        };
    }, [api, tracker, id, version]);

    const items = data ? [
        {
            key: "tracker",
            label: trackerLabel,
            wide: true,
            children: <a href={buildMangaUrl(id)} target="_blank" rel="noreferrer">{data.title}</a>,
        },
        {
            key: "owned",
            label: "Owned",
            wide: true,
            children: <>
                {detail.owned?.title && `${detail.owned.title}: `}
                {detail.owned ? <OwnedLink owned={detail.owned} /> : <Text type="secondary">-</Text>}
                {detail.manual && <Tag style={{ marginInlineStart: 8 }}>Set by an admin</Tag>}
            </>,
        },
        {
            key: "nsfw",
            label: "Nsfw",
            children: <CatalogTag catalog={NSFW_CATALOG} value={data.nsfw} style={noMargin} />,
        },
        {
            key: "volumes",
            label: "Volumes read",
            children: progressText(data.num_volumes_read, data.num_volumes),
        },
        {
            key: "chapters",
            label: "Chapters read",
            children: progressText(data.num_chapters_read, data.num_chapters),
        },
        {
            key: "score",
            label: "Score",
            children: data.score ?? <Text type="secondary">-</Text>,
        },
        {
            key: "title",
            label: "Title",
            wide: true,
            children: data.title,
        },
        {
            key: "title_en",
            label: "Title english",
            wide: true,
            children: data.title_en || <Text type="secondary">-</Text>,
        },
    ] : [];

    return (
        <DetailLayout
            title={data?.title ?? `${trackerLabel} manga ${id}`}
            tags={data ? (
                <>
                    <CatalogTag catalog={MANGA_STATUS_CATALOG} value={data.status} style={noMargin} />
                    <CatalogTag catalog={MANGA_MEDIA_TYPE_CATALOG} value={data.media_type} color={MEDIA_TYPE_TAG_COLOR} style={noMargin} />
                </>
            ) : null}
            actions={data && isAdmin && (!isNovel(data.media_type) || user.roles.includes("ROLE_USER_BOOKS")) ? (
                <Button size="small" icon={<LinkOutlined />} onClick={() => onEditLink(detail)}>Edit link</Button>
            ) : null}
            loading={!data && !error}
            error={error}
        >
            <DetailDescriptions items={items} />
        </DetailLayout>
    );
}
