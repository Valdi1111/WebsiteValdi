import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import ExternalTitleLink from "@AnimeBundle/components/ExternalTitleLink";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import useIsAnimeAdmin from "@AnimeBundle/components/useIsAnimeAdmin";
import { useDetailDrawer, useDetailHost } from "@AnimeBundle/components/detail/DetailDrawerContext";
import DownloadsSummary from "@AnimeBundle/components/detail/DownloadsSummary";
import {
    AIRING_STATUS_CATALOG,
    ANIME_MEDIA_TYPE_CATALOG,
    ANIME_STATUS_CATALOG,
    MEDIA_TYPE_TAG_COLOR,
    NSFW_CATALOG,
    progressText,
} from "@AnimeBundle/components/list-anime/listAnimeCatalogs";
import MissingEpisodes from "@AnimeBundle/components/season-folders/MissingEpisodes";
import { CatalogTag, errorDetail } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import {
    SeasonFolderButton,
    SeasonFolderLink,
    useSeasonFolderLookup,
} from "@AnimeBundle/components/season-folders/SeasonFolderShortcut";
import {
    DetailDescriptions,
    DetailLayout,
    DetailSection,
} from "@CoreBundle/components/detail/DetailDrawer";
import { Alert, Spin, Tooltip, Typography } from "antd";
import React from "react";

const { Text } = Typography;

const noMargin = { marginInlineEnd: 0 };

/**
 * The detail of an anime of the cached list, in the detail drawer, for an explicit tracker.
 *
 * - Header: its title, with the status and media type tags (the catalogs of the List Anime table). Admin
 *   action: "Associate folder" / "Edit association", the same button as the download detail, for this tracker and
 *   anime; the dialog opens above the detail.
 * - The tracker link, nsfw, whether it is airing, the episodes watched, the score, the titles, and its season folder (looked up when the detail
 *   opens and after every library change; its folder opens the season folder detail).
 * - Missing episodes: only its own ones, when other anime share its season folder (GET /{tracker}/anime/{id}/missing-episodes);
 *   no section for an anime that is not downloaded automatically, nor for a film.
 * - Downloads: every download that has a tracker row for this anime, also the ones triggered by another tracker
 *   (GET /{tracker}/anime/{id}/downloads), counted per state, with the latest ones opening their own detail.
 *
 * @param {string} tracker
 * @param {number} id the anime
 */
export default function ListAnimeDetail({ tracker, id }) {
    const api = useBackendApi();
    const { libraryVersion, downloadsVersion } = useDetailDrawer();
    const { seasonFolderDialog } = useDetailHost();
    const isAdmin = useIsAnimeAdmin();
    const trackerConfig = TRACKER_CATALOG[tracker];
    const trackerLabel = trackerConfig?.label ?? tracker;

    const [data, setData] = React.useState(null);
    const [error, setError] = React.useState(null);
    // {summary} or {error}; null while loading
    const [downloads, setDownloads] = React.useState(null);
    // {missing} or {error}; null while loading
    const [gaps, setGaps] = React.useState(null);
    // Bumped when the missing episodes shown turn out to be out of date
    const [reloadToken, setReloadToken] = React.useState(0);
    const reloadGaps = React.useCallback(() => setReloadToken(token => token + 1), []);

    const seasonLookup = useSeasonFolderLookup(tracker, id, libraryVersion);
    const target = React.useMemo(() => ({ tracker, tracker_id: id }), [tracker, id]);

    React.useEffect(() => {
        let active = true;
        api.listAnime()
            .getId(tracker, id)
            .then(res => {
                if (active) {
                    setData(res.data);
                    setError(null);
                }
            }, err => {
                if (active) {
                    setError(errorDetail(err, "The anime could not be loaded."));
                }
            });
        return () => {
            active = false;
        };
    }, [api, tracker, id]);

    React.useEffect(() => {
        let active = true;
        api.listAnime()
            .missing(tracker, id)
            .then(res => {
                if (active) {
                    setGaps({ missing: res.data.missing, error: null });
                }
            }, err => {
                if (active) {
                    setGaps({ missing: null, error: errorDetail(err, "The missing episodes could not be loaded.") });
                }
            });
        return () => {
            active = false;
        };
    }, [api, tracker, id, libraryVersion, downloadsVersion, reloadToken]);

    // The downloads move with the season folder: loaded again after every library change, and after a download changed
    React.useEffect(() => {
        let active = true;
        api.tracker()
            .animeDownloads(tracker, id)
            .then(res => {
                if (active) {
                    setDownloads({ summary: res.data, error: null });
                }
            }, err => {
                if (active) {
                    setDownloads({ summary: null, error: errorDetail(err, "The downloads could not be loaded.") });
                }
            });
        return () => {
            active = false;
        };
    }, [api, tracker, id, libraryVersion, downloadsVersion]);

    const items = React.useMemo(() => {
        if (!data) {
            return [];
        }
        return [
            {
                key: "tracker",
                label: trackerLabel,
                wide: true,
                children: trackerConfig ? (
                    <ExternalTitleLink id={data.id} url={trackerConfig.buildAnimeUrl(data.id)} initialTitle={data.title} />
                ) : data.id,
            },
            {
                key: "nsfw",
                label: "Nsfw",
                children: <CatalogTag catalog={NSFW_CATALOG} value={data.nsfw} style={noMargin} />,
            },
            {
                key: "airing",
                label: "Airing",
                children: data.airing_status
                    ? <CatalogTag catalog={AIRING_STATUS_CATALOG} value={data.airing_status} style={noMargin} />
                    : "Unknown",
            },
            {
                key: "watched",
                label: "Watched",
                children: progressText(data.num_episodes_watched, data.num_episodes),
            },
            {
                key: "score",
                label: "Score",
                children: data.score ?? <Text type="secondary">-</Text>,
            },
        ];
    }, [data, trackerConfig, trackerLabel]);

    const longItems = data ? [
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
        {
            key: "season_folder",
            label: <Tooltip title="The season folder of this anime: click it to open its details">Season folder</Tooltip>,
            wide: true,
            children: <SeasonFolderLink tracker={tracker} animeId={id} lookup={seasonLookup} />,
        },
    ] : [];

    const actions = isAdmin && data ? (
        <SeasonFolderButton
            trigger={target}
            lookup={seasonLookup}
            checking={seasonFolderDialog.checking !== null}
            onOpen={season => seasonFolderDialog.openDialog(tracker, id, season)}
            onCheckAndOpen={() => seasonFolderDialog.checkAndOpen(tracker, id)}
        />
    ) : null;

    return (
        <DetailLayout
            title={data?.title ?? `${trackerLabel} anime ${id}`}
            tags={data ? (
                <>
                    <CatalogTag catalog={ANIME_STATUS_CATALOG} value={data.status} style={noMargin} />
                    <CatalogTag catalog={ANIME_MEDIA_TYPE_CATALOG} value={data.media_type} color={MEDIA_TYPE_TAG_COLOR} style={noMargin} />
                </>
            ) : null}
            actions={actions}
            loading={!data && !error}
            error={error}
        >
            <DetailDescriptions items={[...items, ...longItems]} />
            {(gaps?.error || (gaps?.missing && gaps.missing.skipped !== "film")) && (
                <DetailSection title="Missing episodes">
                    {gaps.error
                        ? <Alert type="error" showIcon title="The missing episodes could not be loaded" description={gaps.error} />
                        : (
                            <MissingEpisodes
                                tracker={tracker}
                                id={Number(id)}
                                title={data?.title}
                                missing={gaps.missing}
                                returnTo={{ type: "list_anime", tracker, id }}
                                onReload={reloadGaps}
                            />
                        )}
                </DetailSection>
            )}
            <DetailSection title="Downloads">
                {downloads === null && <Spin />}
                {downloads?.error && <Alert type="error" showIcon title="The downloads could not be loaded" description={downloads.error} />}
                {downloads?.summary && (
                    <DownloadsSummary summary={downloads.summary} emptyText="No download of this anime." />
                )}
            </DetailSection>
        </DetailLayout>
    );
}
