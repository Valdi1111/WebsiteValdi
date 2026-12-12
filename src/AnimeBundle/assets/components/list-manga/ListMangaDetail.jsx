import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import ExternalTitleLink from "@AnimeBundle/components/ExternalTitleLink";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import { DetailDescriptions, DetailLayout } from "@AnimeBundle/components/detail/DetailDrawer";
import { MEDIA_TYPE_TAG_COLOR, NSFW_CATALOG } from "@AnimeBundle/components/list-anime/listAnimeCatalogs";
import { MANGA_MEDIA_TYPE_CATALOG, MANGA_STATUS_CATALOG } from "@AnimeBundle/components/list-manga/listMangaCatalogs";
import { CatalogTag, errorDetail } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { Typography } from "antd";
import React from "react";

const { Text } = Typography;

const noMargin = { marginInlineEnd: 0 };

/**
 * The detail of a manga of the cached list, in the detail drawer, for an explicit tracker: its title with the status
 * and media type tags (the catalogs of the List Manga table), the tracker link, nsfw, volumes, chapters and the
 * titles. Read-only: no action.
 *
 * @param {string} tracker
 * @param {number} id the manga
 */
export default function ListMangaDetail({ tracker, id }) {
    const api = useBackendApi();
    const trackerConfig = TRACKER_CATALOG[tracker];
    const trackerLabel = trackerConfig?.label ?? tracker;

    const [data, setData] = React.useState(null);
    const [error, setError] = React.useState(null);

    React.useEffect(() => {
        let active = true;
        api.listManga()
            .getId(tracker, id)
            .then(res => {
                if (active) {
                    setData(res.data);
                    setError(null);
                }
            }, err => {
                if (active) {
                    setError(errorDetail(err, "The manga could not be loaded."));
                }
            });
        return () => {
            active = false;
        };
    }, [api, tracker, id]);

    const items = data ? [
        {
            key: "tracker",
            label: trackerLabel,
            children: trackerConfig ? (
                <ExternalTitleLink id={data.id} url={trackerConfig.buildMangaUrl(data.id)} initialTitle={data.title} />
            ) : data.id,
        },
        {
            key: "nsfw",
            label: "Nsfw",
            children: <CatalogTag catalog={NSFW_CATALOG} value={data.nsfw} style={noMargin} />,
        },
        {
            key: "volumes",
            label: "Volumes",
            children: data.num_volumes,
        },
        {
            key: "chapters",
            label: "Chapters",
            children: data.num_chapters,
        },
    ] : [];

    const longItems = data ? [
        {
            key: "title",
            label: "Title",
            children: data.title,
        },
        {
            key: "title_en",
            label: "Title english",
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
            loading={!data && !error}
            error={error}
        >
            <DetailDescriptions items={items} />
            <div style={{ height: 16 }} />
            <DetailDescriptions items={longItems} column={1} />
        </DetailLayout>
    );
}
